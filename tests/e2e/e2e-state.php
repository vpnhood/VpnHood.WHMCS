<?php
/**
 * e2e-state.php — scenario driver for the browser (Playwright) tests. Runs ON
 * the dev box (uploaded by run-e2e.sh), prints one JSON line per invocation.
 *
 * Uses a DEDICATED client (e2e-buyer@vpnhood.test) so the browser tests can
 * never collide with the integration suites' shared buyer. Services for the
 * cart-notice scenarios are created WITHOUT autosetup (no access-manager
 * call — the notice only reads tblhosting), and the bulk scenario places a
 * real qty-2 CSV order whose batch tokens `clean` expires + disables again.
 *
 * `held-client` creates what the checkout hold leaves behind — a fresh
 * unconfirmed client (e2e-verify-*@vpnhood.test, password E2E_CLIENT_PASSWORD)
 * with one unpaid paymenthood order — and prints its ids; `verify-token <email>` prints
 * the address-confirmation token WHMCS mailed a new user; `drop-verify-clients`
 * removes every such client together with its orders and invoices.
 *
 * `paid-key` places a real key paid by a transaction, for the admin Refund form;
 * `service-state <id>` prints a service's status and whether its key is enabled.
 *
 * `ticket-ip-setting <on|off|unset>` sets Clear Ticket IP Addresses and prints what it was;
 * `newest-ticket` prints the client's newest ticket and whether it keeps an IP; `drop-tickets`
 * deletes the client's tickets (`clean` does too).
 *
 * Usage: E2E_CLIENT_PASSWORD=… php e2e-state.php <clean|onetime-key|renewing|bulk|paid-key|service-state <id>|held-client|verify-token <email>|drop-verify-clients|ticket-ip-setting <on|off|unset>|newest-ticket|drop-tickets>
 */

/**
 * The dev WHMCS's web root. This repo is public and never names the server, so the box itself is
 * asked: WHMCS_DEV_WEBROOT when a runner passes it, otherwise the one WHMCS install under ~/web
 * (~/web/<site>/public_html).
 */
function devWebroot(): string
{
    $root = getenv('WHMCS_DEV_WEBROOT');
    if ($root) {
        return rtrim($root, '/');
    }
    $found = glob(getenv('HOME') . '/web/*/public_html/configuration.php') ?: [];
    if (count($found) !== 1) {
        fwrite(STDERR, 'expected one WHMCS install under ~/web, found ' . count($found) . "; set WHMCS_DEV_WEBROOT\n");
        exit(1);
    }
    return dirname($found[0]);
}

define('WEBROOT', devWebroot());

require WEBROOT . '/init.php';
require_once WEBROOT . '/modules/servers/vpnhoodstore/lib/AsyncApiClientFactory.php';
require_once WEBROOT . '/modules/servers/vpnhoodstore/lib/ApiService.php';

use WHMCS\Database\Capsule;
use WHMCS\Module\Server\VpnHoodStore\ApiService;

const E2E_EMAIL = 'e2e-buyer@vpnhood.test';
const PID_ONETIME = 15;   // reseller-one-month-premium-code (vpnhoodstore, onetime)
const PID_RECURRING = 16; // reseller-one-month-premium-code-subscription (vpnhoodstore, recurring)
const PID_BULK = 33;      // reseller-bulk-csv-premium-code (vpnhoodstore, CSV delivery)

function fail(string $message): void
{
    fwrite(STDERR, $message . "\n");
    exit(1);
}

function api(string $command, array $params): array
{
    $result = localAPI($command, $params);
    if (($result['result'] ?? '') !== 'success') {
        fail("$command failed: " . json_encode($result));
    }
    return $result;
}

/** Place an order for the e2e client; returns [orderId, serviceId, invoiceId]. */
/** Delete every ticket of the client (DeleteTicket takes replies and ratings with it); the count deleted. */
function dropTickets(int $clientId): int
{
    $ticketIds = Capsule::table('tbltickets')->where('userid', $clientId)->pluck('id')->all();
    foreach ($ticketIds as $ticketId) {
        localAPI('DeleteTicket', ['ticketid' => (int) $ticketId]);
    }
    return count($ticketIds);
}

function placeOrder(int $clientId, int $productId, bool $autosetup): array
{
    $add = api('AddOrder', [
        'clientid'       => $clientId,
        'pid'            => [$productId],
        'billingcycle'   => ['onetime'],
        'paymentmethod'  => 'banktransfer',
        'noemail'        => true,
        'noinvoiceemail' => true,
    ]);
    $orderId = (int) $add['orderid'];
    $serviceId = (int) explode(',', (string) ($add['productids'] ?? ''))[0];
    $invoiceId = (int) ($add['invoiceid'] ?? 0);
    api('AcceptOrder', ['orderid' => $orderId, 'autosetup' => $autosetup, 'sendemail' => false]);
    if ($invoiceId > 0) {
        localAPI('UpdateInvoice', ['invoiceid' => $invoiceId, 'status' => 'Cancelled']);
    }
    return [$orderId, $serviceId, $invoiceId];
}

/** Expire + disable the manager tokens behind a bulk service, via its own CSV export. */
function neutralizeBulkTokens(int $clientId, int $orderId): int
{
    try {
        $apiService = new ApiService();
        $csv = $apiService->getAccessCodeCsvFile((string) $clientId, (string) $orderId);
        $lines = array_values(array_filter(array_map('trim', explode("\n", $csv)), fn ($l) => $l !== ''));
        if (count($lines) < 2) {
            return 0;
        }
        $header = array_map('trim', str_getcsv($lines[0]));
        $idColumn = array_search('AccessTokenId', $header, true);
        if ($idColumn === false) {
            return 0;
        }
        $expireNow = (new DateTime('now', new DateTimeZone('UTC')))->format('Y-m-d');
        $count = 0;
        foreach (array_slice($lines, 1) as $row) {
            $tokenId = trim((string) (str_getcsv($row)[$idColumn] ?? ''));
            if ($tokenId === '') {
                continue;
            }
            $apiService->updateAccessToken($tokenId, [
                'expirationTime' => ['value' => $expireNow],
                'isEnabled'      => ['value' => false],
            ]);
            $count++;
        }
        return $count;
    } catch (Throwable $e) {
        fwrite(STDERR, 'token neutralize skipped: ' . $e->getMessage() . "\n");
        return 0;
    }
}

$scenario = $argv[1] ?? '';

// -- the dedicated client ----------------------------------------------------
$clientId = (int) (Capsule::table('tblclients')->where('email', E2E_EMAIL)->value('id') ?? 0);
if ($clientId === 0) {
    $password = getenv('E2E_CLIENT_PASSWORD') ?: '';
    if ($password === '') {
        fail('E2E_CLIENT_PASSWORD is required to create the e2e client');
    }
    $result = api('AddClient', [
        'firstname'      => 'E2E',
        'lastname'       => 'Browser',
        'email'          => E2E_EMAIL,
        'password2'      => $password,
        'country'        => 'US',
        'skipvalidation' => true,
        'noemail'        => true,
    ]);
    $clientId = (int) $result['clientid'];
}

switch ($scenario) {
    case 'clean':
        $services = Capsule::table('tblhosting')->where('userid', $clientId)->get(['id', 'orderid']);
        foreach ($services as $service) {
            $isBulk = Capsule::table('tblcustomfieldsvalues as v')
                ->join('tblcustomfields as f', 'f.id', '=', 'v.fieldid')
                ->where('v.relid', (int) $service->id)
                ->where('f.fieldname', 'like', 'bulkDelivery%')
                ->where('v.value', 'yes')->exists();
            if ($isBulk) {
                neutralizeBulkTokens($clientId, (int) $service->orderid);
            } else {
                localAPI('ModuleTerminate', ['serviceid' => (int) $service->id]); // best-effort
            }
            Capsule::table('tblhosting')->where('id', (int) $service->id)->delete();
        }
        $orderIds = Capsule::table('tblorders')->where('userid', $clientId)->pluck('id')->all();
        foreach ($orderIds as $orderId) {
            localAPI('CancelOrder', ['orderid' => (int) $orderId, 'cancelsub' => false]);
            localAPI('DeleteOrder', ['orderid' => (int) $orderId]);
        }
        $invoiceIds = Capsule::table('tblinvoices')->where('userid', $clientId)->pluck('id')->all();
        foreach ($invoiceIds as $invoiceId) {
            Capsule::table('tblaccounts')->where('invoiceid', (int) $invoiceId)->delete();
            Capsule::table('tblinvoiceitems')->where('invoiceid', (int) $invoiceId)->delete();
            Capsule::table('tblinvoices')->where('id', (int) $invoiceId)->delete();
        }
        echo json_encode(['clientId' => $clientId, 'cleaned' => count($services), 'tickets' => dropTickets($clientId)]) . "\n";
        break;

    case 'ticket-ip-setting':
        // Clear Ticket IP Addresses as VpnHood! MANAGER Configuration stores it: on, off ('') or
        // unset (no row); prints what it was, which the spec puts back
        $previous = Capsule::table('tbladdonmodules')->where('module', 'vpnhoodconfig')
            ->where('setting', 'ClearTicketIpAddresses')->value('value');
        $wanted = $argv[2] ?? '';
        Capsule::table('tbladdonmodules')->where('module', 'vpnhoodconfig')->where('setting', 'ClearTicketIpAddresses')->delete();
        if ($wanted !== 'unset') {
            Capsule::table('tbladdonmodules')->insert(['module' => 'vpnhoodconfig', 'setting' => 'ClearTicketIpAddresses',
                'value' => $wanted === 'on' ? 'on' : '']);
        }
        echo json_encode(['previous' => $previous ?? 'unset']) . "\n";
        break;
    case 'newest-ticket':
        // the e2e client's newest ticket, and whether WHMCS keeps an IP on it (never the IP itself)
        $ticket = Capsule::table('tbltickets')->where('userid', $clientId)->orderByDesc('id')->first(['id', 'tid', 'c', 'ipaddress']);
        echo json_encode($ticket === null ? null : ['id' => (int) $ticket->id, 'tid' => (string) $ticket->tid,
            'c' => (string) $ticket->c, 'hasIp' => (string) $ticket->ipaddress !== '']) . "\n";
        break;
    case 'drop-tickets':
        echo json_encode(['dropped' => dropTickets($clientId)]) . "\n";
        break;

    case 'onetime-key':
        [, $serviceId] = placeOrder($clientId, PID_ONETIME, autosetup: false);
        api('UpdateClientProduct', ['serviceid' => $serviceId, 'status' => 'Active']);
        echo json_encode(['clientId' => $clientId, 'serviceId' => $serviceId]) . "\n";
        break;

    case 'renewing':
        [, $serviceId] = placeOrder($clientId, PID_RECURRING, autosetup: false);
        api('UpdateClientProduct', [
            'serviceid'   => $serviceId,
            'status'      => 'Active',
            'nextduedate' => date('Y-m-d', strtotime('+20 days')),
        ]);
        echo json_encode(['clientId' => $clientId, 'serviceId' => $serviceId]) . "\n";
        break;

    case 'bulk':
        [$orderId, $serviceId] = placeOrder($clientId, PID_BULK, autosetup: false);
        // quantity is a cart concept (the AddOrder API ignores qty — probed);
        // stamp it the way the cart would, then provision the batch for real
        Capsule::table('tblhosting')->where('id', $serviceId)->update(['qty' => 2]);
        $module = localAPI('ModuleCreate', ['serviceid' => $serviceId]);
        if (($module['result'] ?? '') !== 'success') {
            fail('ModuleCreate failed: ' . json_encode($module));
        }
        api('UpdateClientProduct', ['serviceid' => $serviceId, 'status' => 'Active']);
        echo json_encode(['clientId' => $clientId, 'serviceId' => $serviceId, 'orderId' => $orderId]) . "\n";
        break;

    case 'held-client':
        $password = getenv('E2E_CLIENT_PASSWORD') ?: '';
        if ($password === '') {
            fail('E2E_CLIENT_PASSWORD is required to create the held client');
        }
        $email = 'e2e-verify-' . bin2hex(random_bytes(4)) . '@vpnhood.test';
        $result = api('AddClient', [
            'firstname'      => 'E2E',
            'lastname'       => 'Held',
            'email'          => $email,
            'password2'      => $password,
            'country'        => 'US',
            'skipvalidation' => true,
            'noemail'        => true,
        ]);
        $heldId = (int) $result['clientid'];
        // the order as checkout leaves it: unpaid, unaccepted, gateway paymenthood
        $add = api('AddOrder', [
            'clientid'       => $heldId,
            'pid'            => [PID_ONETIME],
            'billingcycle'   => ['onetime'],
            'paymentmethod'  => 'paymenthood',
            'noemail'        => true,
            'noinvoiceemail' => true,
        ]);
        echo json_encode([
            'clientId'  => $heldId,
            'email'     => $email,
            'orderId'   => (int) $add['orderid'],
            'invoiceId' => (int) ($add['invoiceid'] ?? 0),
        ]) . "\n";
        break;
    case 'verify-token':
        // the token of the link WHMCS mails a new user (index.php?rp=/user/verify/<token>)
        $email = $argv[2] ?? '';
        $user = Capsule::table('tblusers')->where('email', $email)->first(['id', 'email_verification_token']);
        if ($user === null || (string) $user->email_verification_token === '') {
            fail("no pending address confirmation for '$email'");
        }
        echo json_encode(['userId' => (int) $user->id, 'token' => (string) $user->email_verification_token]) . "\n";
        break;
    case 'paymenthood-log-max':
        // the newest row the PaymentHood gateway module wrote to WHMCS's module log: its id grows
        // whenever the gateway runs (renders a pay button, starts a payment)
        echo json_encode(['max' => (int) Capsule::table('tblmodulelog')->where('module', 'like', '%paymenthood%')->max('id')]) . "\n";
        break;
    case 'drop-verify-clients':
        // DeleteClient takes the orders, invoices and (unprovisioned) services with it;
        // deleteusers drops the tblusers row, so the address is registrable again
        $ids = Capsule::table('tblclients')
            ->where('email', 'like', 'e2e-verify-%@vpnhood.test')
            ->pluck('id')->all();
        foreach ($ids as $id) {
            localAPI('DeleteClient', ['clientid' => (int) $id, 'deleteusers' => true]);
        }
        echo json_encode(['dropped' => count($ids)]) . "\n";
        break;
    case 'paid-key':
        // a real key on an invoice paid by a transaction, which the admin Refund form can refund
        $add = api('AddOrder', [
            'clientid'       => $clientId,
            'pid'            => [PID_ONETIME],
            'billingcycle'   => ['onetime'],
            'paymentmethod'  => 'banktransfer',
            'noemail'        => true,
            'noinvoiceemail' => true,
        ]);
        $invoiceId = (int) $add['invoiceid'];
        $total = (string) Capsule::table('tblinvoices')->where('id', $invoiceId)->value('total');
        api('AddInvoicePayment', [
            'invoiceid' => $invoiceId,
            'transid'   => "e2e-$invoiceId",
            'gateway'   => 'banktransfer',
            'amount'    => $total,
            'noemail'   => true,
        ]);
        api('AcceptOrder', ['orderid' => (int) $add['orderid'], 'autosetup' => true, 'sendemail' => false]);
        echo json_encode([
            'clientId'  => $clientId,
            'serviceId' => (int) explode(',', (string) $add['productids'])[0],
            'invoiceId' => $invoiceId,
            'total'     => $total,
        ]) . "\n";
        break;
    case 'service-state':
        // the service's WHMCS status and whether its key is enabled at the access manager
        $serviceId = (int) ($argv[2] ?? 0);
        $tokenId = (string) Capsule::table('tblcustomfieldsvalues as v')
            ->join('tblcustomfields as f', 'f.id', '=', 'v.fieldid')
            ->where('v.relid', $serviceId)
            ->where('f.type', 'product')
            ->whereRaw("SUBSTRING_INDEX(f.fieldname, '|', 1) = 'accessTokenId'")
            ->value('v.value');
        if ($tokenId === '') {
            fail("service #$serviceId has no accessTokenId");
        }
        $token = json_decode((new ApiService())->getAccessCode($tokenId), true);
        echo json_encode([
            'status'     => (string) Capsule::table('tblhosting')->where('id', $serviceId)->value('domainstatus'),
            'keyEnabled' => $token['accessToken']['isEnabled'] ?? null,
        ]) . "\n";
        break;
    default:
        fail('unknown scenario: ' . $scenario);
}
