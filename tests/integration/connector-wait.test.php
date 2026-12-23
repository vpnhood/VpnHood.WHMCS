<?php
/**
 * connector-wait.test.php — a paid order the Hub did not answer is created again by the partner's
 * cron, for 72 hours (VpnHood.WHMCS.Partner: vpnhoodpartner_scheduleRetry, and hooks.php's
 * vpnhoodpartnerconfig_createWaitingServices, which WHMCS runs as AfterCronJob). Driven the way a
 * partner's WHMCS drives it: a real order, its payment, WHMCS's own Create, then the hook.
 *
 * Runs ON the dev server, uploaded and driven by connector-wait.test.sh. The Hub's address and the
 * product's welcome email are changed in temporary tables, which only this process's database
 * connection sees, so other tests and the dev site keep theirs.
 *
 * Usage: php connector-wait.test.php <part> <folder> [the fake Hub's address]; prints a JSON report.
 *   fake        every rule, against lib/fake-hub.php, whose folder is <folder>; nothing is spent
 *   cron-order  a paid order while the Hub is out of reach, left for WHMCS's own cron
 *   cron-check  what that cron run made of it, through the dev WHMCS's own Hub; then terminated
 */

require __DIR__ . '/lib/common.php';

use WHMCS\Database\Capsule;

const FEATURES_SETTING = 'VpnHoodPartnerHubFeatures';
const CONNECTOR_SLUG   = 'partner-one-month-premium-code';
const NO_HUB           = 'http://127.0.0.1:9'; // nothing listens on the discard port

[, $part, $dir] = $argv;
$fakeHub = $argv[3] ?? '';

$buyerId = (int) (clientByEmail($db, BUYER_EMAIL)['id'] ?? 0);
$productId = (int) (one($db, "SELECT p.id FROM tblproducts p LEFT JOIN tblproducts_slugs s ON s.product_id=p.id AND s.active=1
    WHERE p.slug=? OR s.slug=? LIMIT 1", [CONNECTOR_SLUG, CONNECTOR_SLUG])['id'] ?? 0);
$welcomeId = (int) Capsule::table('tblemailtemplates')->where('type', 'product')->where('language', '')->where('disabled', 0)->min('id');
if ($buyerId === 0 || $productId === 0 || $welcomeId === 0) {
    bad('fixtures missing — run tests/bootstrap/init-skeleton.sh first');
    finish();
}
if (!function_exists('vpnhoodpartnerconfig_createWaitingServices')) {
    bad('WHMCS did not load the connector\'s cron hook — run scripts/deploy-dev.sh partner');
    finish();
}

// -------------------------------------------------------------------- helpers

function expect(bool $condition, string $message, $detail = null): void
{
    $condition ? ok($message) : bad($message . ($detail !== null ? ' — ' . json_encode($detail) : ''));
}

function useHub(string $address): void
{
    Capsule::table('tbladdonmodules')->where('module', 'vpnhoodpartnerconfig')->where('setting', 'HubUrl')->update(['value' => $address]);
}

/** What the fake Hub answers next, then "ok"; forgets the requests it had. */
function plan(string ...$steps): void
{
    global $dir, $fakeHub;
    file_put_contents("$dir/plan.json", json_encode($steps));
    @unlink("$dir/requests.log");
    useHub($fakeHub);
}

/** The orders the fake Hub got since plan(). */
function orders(): int
{
    global $dir;
    return substr_count((string) @file_get_contents("$dir/requests.log"), 'order ');
}

function prop(int $serviceId, string $name): string
{
    global $db;
    return (string) serviceProperty($db, $serviceId, $name);
}

function status(int $serviceId): string
{
    return (string) Capsule::table('tblhosting')->where('id', $serviceId)->value('domainstatus');
}

/** The last error of the service's entry in Utilities > Module Queue; '' once it is resolved. */
function queueError(int $serviceId): string
{
    return (string) Capsule::table('tblmodulequeue')->where('service_id', $serviceId)->where('completed', 0)->orderByDesc('id')->value('last_attempt_error');
}

function mailsAfter(int $emailId, int $buyerId): array
{
    return Capsule::table('tblemails')->where('id', '>', $emailId)->where('userid', $buyerId)->pluck('subject')->all();
}

$orderIds = [];

/** The buyer orders and pays while the Hub is out of reach, so WHMCS's Create at the payment fails. */
function paidOrderWithoutHub(): int
{
    global $buyerId, $productId, $orderIds;
    useHub(NO_HUB);
    $add = localAPI('AddOrder', ['clientid' => $buyerId, 'pid' => $productId, 'billingcycle' => 'onetime',
        'paymentmethod' => 'banktransfer', 'noemail' => true, 'noinvoiceemail' => true]);
    if (($add['result'] ?? '') !== 'success') {
        bad('buyer order placed — ' . json_encode($add));
        finish();
    }
    $orderIds[] = (int) $add['orderid'];
    localAPI('AddInvoicePayment', ['invoiceid' => (int) $add['invoiceid'], 'transid' => 'vhwait-' . $add['invoiceid'],
        'gateway' => 'banktransfer', 'date' => date('Y-m-d H:i:s'), 'noemail' => true]);
    return (int) explode(',', (string) $add['productids'])[0];
}

function invoiceOf(int $serviceId): int
{
    return (int) Capsule::table('tblhosting as h')->join('tblorders as o', 'o.id', '=', 'h.orderid')->where('h.id', $serviceId)->value('o.invoiceid');
}

/** One run of the partner's cron, as far as it concerns the connector. */
function cron(): void
{
    vpnhoodpartnerconfig_createWaitingServices();
}

function setRetryUntil(int $serviceId, string $value): void
{
    \WHMCS\Service\Service::find($serviceId)->serviceProperties->save(['hubRetryUntil' => $value]);
}

function resellerCredit(): float
{
    global $db;
    return round((float) clientByEmail($db, RESELLER_EMAIL)['credit'], 2);
}

function removeOrder(int $orderId): void
{
    $serviceId = (int) Capsule::table('tblhosting')->where('orderid', $orderId)->value('id');
    localAPI('UpdateClientProduct', ['serviceid' => $serviceId, 'status' => 'Cancelled']);
    localAPI('CancelOrder', ['orderid' => $orderId]);
    localAPI('DeleteOrder', ['orderid' => $orderId]);
    Capsule::table('tblmodulequeue')->where('service_id', $serviceId)->where('module_name', 'vpnhoodpartner')->delete();
    expect(!Capsule::table('tblorders')->where('id', $orderId)->exists(), "cleanup: order #$orderId removed");
}

// ------------------------------------------------------------------ WHMCS's own cron

if ($part === 'cron-order') {
    Capsule::statement('CREATE TEMPORARY TABLE tbladdonmodules AS SELECT * FROM tbladdonmodules');
    $serviceId = paidOrderWithoutHub();
    expect(status($serviceId) === 'Pending' && prop($serviceId, 'hubRetryUntil') !== '', "service #$serviceId waits for the next cron run");
    file_put_contents("$dir/cron.json", json_encode(['service' => $serviceId, 'order' => $orderIds[0], 'credit' => resellerCredit()]));
    finish();
}
if ($part === 'cron-check') {
    $state = json_decode((string) file_get_contents("$dir/cron.json"), true);
    $serviceId = (int) $state['service'];
    $upstream = prop($serviceId, 'upstreamOrderId');
    expect(status($serviceId) === 'Active' && $upstream !== '' && prop($serviceId, 'accessCode') !== '' && prop($serviceId, 'hubRetryUntil') === '',
        "WHMCS's own cron created the service (upstream order #$upstream)", [status($serviceId), queueError($serviceId)]);
    $charged = round($state['credit'] - resellerCredit(), 2);
    $bought = Capsule::table('mod_vpnhood_partner_purchases')->where('customer_reference', (string) $serviceId)->count();
    expect($charged > 0 && $bought === 1, 'the Hub sold one key and charged once', [$charged, $bought]);
    if (status($serviceId) === 'Active') {
        $r = localAPI('ModuleTerminate', ['serviceid' => $serviceId]);
        expect(($r['result'] ?? '') === 'success', 'cleanup: the key is terminated upstream', $r);
    }
    removeOrder((int) $state['order']);
    finish();
}

// ------------------------------------------------------------------ every rule, against the fake Hub

$features = Capsule::table('tblconfiguration')->where('setting', FEATURES_SETTING)->value('value');
foreach (['tbladdonmodules', 'tblproducts'] as $table) {
    Capsule::statement("CREATE TEMPORARY TABLE $table AS SELECT * FROM $table");
}
Capsule::table('tblproducts')->where('id', $productId)->update(['welcomeemail' => $welcomeId]);

try {
    // The Hub is out of reach at the payment, and still is at the next cron run.
    $first = paidOrderWithoutHub();
    $until = prop($first, 'hubRetryUntil');
    $hours = (strtotime("$until UTC") - time()) / 3600;
    expect(status($first) === 'Pending' && $hours > 71.9 && $hours <= 72, 'a paid order the Hub did not answer waits, for 72 hours', $until);
    expect(str_contains(queueError($first), "until $until UTC"), 'the Module Queue says WHMCS tries again, and until when', queueError($first));

    $second = paidOrderWithoutHub();
    $lastLog = (int) Capsule::table('tblactivitylog')->max('id');
    $start = microtime(true);
    cron();
    $seconds = microtime(true) - $start;
    expect(status($first) === 'Pending' && status($second) === 'Pending' && prop($first, 'hubRetryUntil') === $until,
        'a cron run without the Hub changes nothing, the end time included');
    expect($seconds < 6, 'it stops at the first service without an answer (one try and its retry take 3 s)', $seconds);
    // WHMCS mails the staff "Automatic Setup Failed" for the Create at the payment; a long outage must not repeat it.
    expect(!Capsule::table('tblactivitylog')->where('id', '>', $lastLog)->where('description', 'like', '%Automatic Setup Failed%')->exists(),
        'and mails the staff nothing');

    // The Hub is back.
    $lastMail = (int) Capsule::table('tblemails')->max('id');
    plan();
    cron();
    expect(status($first) === 'Active' && status($second) === 'Active' && orders() === 2, 'once the Hub answers, one cron run creates them all',
        [status($first), status($second), orders()]);
    expect(prop($first, 'accessCode') === 'FAKE-HUB-CODE' && prop($first, 'hubRetryUntil') === '' && queueError($first) === '',
        'the code is stored, the wait is over, and the Module Queue entry is resolved');
    expect(count(mailsAfter($lastMail, $buyerId)) === 2, 'each customer gets the product\'s welcome email', mailsAfter($lastMail, $buyerId));
    plan();
    cron();
    expect(orders() === 0, 'nothing is ordered again after that', orders());

    // "Not yet" goes on waiting; "no" ends it.
    $third = paidOrderWithoutHub();
    plan('running');
    cron();
    expect(orders() === 1 && prop($third, 'hubRetryUntil') !== '', 'an order the Hub is still working on goes on waiting', prop($third, 'hubRetryUntil'));
    plan('no-credit');
    cron();
    expect(orders() === 1 && status($third) === 'Pending' && prop($third, 'hubRetryUntil') === '', 'an order the Hub refuses stops waiting');
    expect(str_contains(queueError($third), 'Insufficient credit') && !str_contains(queueError($third), 'by itself'),
        'and the Module Queue gives the Hub\'s reason, without promising a retry', queueError($third));
    expect(Capsule::table('tblmodulequeue')->where('service_id', $third)->count() === 1, 'the Module Queue holds one entry, however many tries');
    plan();
    cron();
    expect(orders() === 0, 'the next cron run leaves it to the admin', orders());

    // What must not be created: refunded, cancelled, or waiting for too long.
    $later = gmdate('Y-m-d H:i', time() + 3600);
    setRetryUntil($third, $later);
    $invoiceId = invoiceOf($third);
    localAPI('UpdateInvoice', ['invoiceid' => $invoiceId, 'status' => 'Refunded']);
    $invoiceStatus = Capsule::table('tblinvoices')->where('id', $invoiceId)->value('status');
    plan();
    cron();
    expect($invoiceStatus === 'Refunded' && orders() === 0, 'a refunded order is not created', [$invoiceStatus, orders()]);
    localAPI('UpdateInvoice', ['invoiceid' => $invoiceId, 'status' => 'Paid']);

    localAPI('UpdateClientProduct', ['serviceid' => $third, 'status' => 'Cancelled']);
    cron();
    expect(orders() === 0, 'nor is a cancelled service', orders());
    localAPI('UpdateClientProduct', ['serviceid' => $third, 'status' => 'Pending']);

    setRetryUntil($third, gmdate('Y-m-d H:i', time() - 60));
    cron();
    expect(orders() === 0, 'nor is one whose 72 hours are over', orders());
    useHub(NO_HUB);
    $late = localAPI('ModuleCreate', ['serviceid' => $third]);
    expect(prop($third, 'hubRetryUntil') < gmdate('Y-m-d H:i') && !str_contains((string) ($late['message'] ?? ''), 'by itself'),
        'after that, a failed Create starts no new wait and promises none', $late);

    // An addon activated before it had a hook file gets on WHMCS's hook list with the update.
    $hookList = fn () => (string) Capsule::table('tblconfiguration')->where('setting', 'AddonModulesHooks')->value('value');
    $before = $hookList();
    $without = implode(',', array_diff(explode(',', $before), ['vpnhoodpartnerconfig']));
    require_once WEBROOT . '/modules/addons/vpnhoodpartnerconfig/vpnhoodpartnerconfig.php';
    Capsule::table('tblconfiguration')->where('setting', 'AddonModulesHooks')->update(['value' => $without]);
    try {
        vpnhoodpartnerconfig_upgrade(['version' => '1.2.9']);
        $after = $hookList();
    } finally {
        Capsule::table('tblconfiguration')->where('setting', 'AddonModulesHooks')->update(['value' => $before]);
    }
    $sorted = function (string $list) { $names = explode(',', $list); sort($names); return $names; };
    expect($sorted($after) === $sorted($before), 'the update puts the connector on WHMCS\'s hook list, and keeps the others', [$before, $after]);
} finally {
    if ($features === null) {
        Capsule::table('tblconfiguration')->where('setting', FEATURES_SETTING)->delete();
    } else {
        Capsule::table('tblconfiguration')->where('setting', FEATURES_SETTING)->update(['value' => $features]);
    }
    foreach ($orderIds as $orderId) {
        removeOrder($orderId);
    }
}
finish();
