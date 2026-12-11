<?php
/**
 * verify-checkout.test.php — the vpnhoodverify checkout hold, fired through
 * WHMCS's own run_hook() exactly as cart.php fires it after an order:
 *
 *   1. a fresh (post-cutoff, unconfirmed) client with an unpaid order is HELD —
 *      the AfterShoppingCartCheckout hook redirects and exits before WHMCS
 *      would build the gateway link;
 *   2. the same client, once WHMCS marks the address confirmed, is NOT held;
 *   3. an order created outside the cart (API/admin/CLI — WHMCS fires the same
 *      hook for localAPI('AddOrder')) is never held, whoever it belongs to;
 *   4. the helpers behind it: the order resolves to its client, the gate URL
 *      carries the invoice, and an invoice is only "pending" for its owner;
 *   5. the pages a gated client may still reach: the gate page and vpnhoodiap's
 *      as index.php?m=<addon> itself, WHMCS's /user/verify route in its three URL
 *      styles, and nothing that only carries those words in its URL
 *      (viewinvoice.php?id=N&m=vpnhoodverify is the invoice page, Pay button and all);
 *   6. the gate before the page runs (VerifyGate::loadTimeHoldUrl), posing each
 *      request as WHMCS's own root scripts: a held client's invoice, cart, client
 *      area and upgrade pages are turned away before their code runs, the pages
 *      that must stay open are not, nor are scripts outside the root folder;
 *   7. who is confirmed is the account's owner user, not the account's contact
 *      address: changing it in Account Details neither shuts a confirmed client
 *      out nor lets a held one in.
 *
 * The hook itself is two lines around VerifyGate::checkoutHoldUrl() — the URL to
 * redirect to, or '' to let WHMCS carry on — so that decision is what gets
 * exercised here, in-process, with the request dressed up as the buyer's own
 * cart.php (SCRIPT_NAME + session uid) or as an API/CLI caller. (The box has
 * every process-spawning function disabled, so the exit-ing hook cannot be run
 * in a child; this is why the decision lives outside the hook.)
 *
 * Requires the addon active with Enforce Verification = Yes and a valid
 * cutoff (any scope). Creates one throwaway client and deletes it again.
 */

require __DIR__ . '/lib/common.php';
require_once WEBROOT . '/modules/addons/vpnhoodverify/lib/VerifyGate.php';

use WHMCS\Module\Addon\VpnHoodVerify\VerifyGate;

/** The hold decision for one order, with the request posing as cart.php (or not). */
function holdUrl(int $orderId, int $invoiceId, string $as = 'cart', int $sessionClientId = 0): string
{
    $_SERVER['SCRIPT_NAME'] = $as === 'cart' ? '/cart.php' : '/modules/addons/vpnhoodpartnerhub/api.php';
    $_SESSION['uid'] = $sessionClientId;
    try {
        return VerifyGate::checkoutHoldUrl($orderId, $invoiceId);
    } finally {
        unset($_SESSION['uid']);
        $_SERVER['SCRIPT_NAME'] = __FILE__;
    }
}

/**
 * The gate before the page runs, for a request posing as the given method and URL
 * of one of WHMCS's root scripts (or another file), with a client signed in.
 */
function loadTimeHold(string $method, string $uri, int $sessionClientId, string $file = ''): string
{
    $path = (string) parse_url($uri, PHP_URL_PATH);
    $script = preg_match('~^/([a-z]+\.php)~', $path, $m) ? '/' . $m[1] : '/index.php';
    $saved = [$_SERVER['REQUEST_METHOD'] ?? null, $_SERVER['SCRIPT_NAME'] ?? null, $_SERVER['SCRIPT_FILENAME'] ?? null,
        $_SERVER['REQUEST_URI'] ?? null, $_GET, $_SESSION['uid'] ?? null];
    $_SERVER['REQUEST_METHOD'] = $method;
    $_SERVER['SCRIPT_NAME'] = $file !== '' ? '/' . $file : $script;
    $_SERVER['SCRIPT_FILENAME'] = rtrim(ROOTDIR, '/') . ($file !== '' ? '/' . $file : $script);
    $_SERVER['REQUEST_URI'] = $uri;
    $_GET = [];
    parse_str((string) parse_url($uri, PHP_URL_QUERY), $_GET);
    $_REQUEST = $_GET;
    $_SESSION['uid'] = $sessionClientId;
    try {
        return VerifyGate::loadTimeHoldUrl();
    } finally {
        [$_SERVER['REQUEST_METHOD'], $_SERVER['SCRIPT_NAME'], $_SERVER['SCRIPT_FILENAME'], $_SERVER['REQUEST_URI'], $_GET,
            $_SESSION['uid']] = $saved;
        if ($saved[5] === null) {
            unset($_SESSION['uid']);
        }
    }
}

/** Whether the gate lets a request through, with the request posing as the given script and URL. */
function pageAllowed(string $filename, string $script, string $uri): bool
{
    $saved = [$_SERVER['SCRIPT_NAME'] ?? null, $_SERVER['REQUEST_URI'] ?? null, $_GET, $_REQUEST];
    $_SERVER['SCRIPT_NAME'] = $script;
    $_SERVER['REQUEST_URI'] = $uri;
    $_GET = [];
    parse_str((string) parse_url($uri, PHP_URL_QUERY), $_GET);
    $_REQUEST = $_GET;
    try {
        return VerifyGate::pageAllowed($filename, VerifyGate::settings());
    } finally {
        [$_SERVER['SCRIPT_NAME'], $_SERVER['REQUEST_URI'], $_GET, $_REQUEST] = $saved;
    }
}

// -- preconditions --------------------------------------------------------------
$settings = VerifyGate::settings();
if (!$settings['enabled']) {
    bad('vpnhoodverify is not enforcing (GateEnabled off) — enable it on the dev addon first');
    finish();
}
if ($settings['scope'] === VerifyGate::SCOPE_NEW && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $settings['cutoff'])) {
    bad('vpnhoodverify cutoff is missing/malformed — nobody is in scope');
    finish();
}
ok('gate enforcing, scope "' . $settings['scope'] . '", cutoff ' . $settings['cutoff']);

// -- the pages a gated client may reach -----------------------------------------------
$open = [
    ['index', '/index.php', '/index.php?m=vpnhoodverify', 'the gate page'],
    ['index', '/index.php', '/index.php?m=vpnhoodverify&invoice=12', 'the gate page with its invoice'],
    ['index', '/index.php', '/?m=vpnhoodverify', 'the gate page at the site root'],
    ['index', '/index.php', '/index.php?m=vpnhoodiap', 'vpnhoodiap\'s page'],
    ['index', '/index.php', '/index.php?m=vpnhoodiap&action=verify-email', 'vpnhoodiap\'s page by its verify-email action'],
    ['index', '/index.php', '/index.php?rp=/user/verify/abc123', 'the verification link, basic URL'],
    ['index', '/index.php', '/index.php/user/verify/abc123', 'the verification link, friendly index.php URL'],
    ['index', '/index.php', '/user/verify/abc123', 'the verification link, full friendly URL'],
    ['index', '/index.php', '/user/verify/abc123?rp=/user/verify/abc123', 'the verification link named twice alike'],
    ['logout', '/logout.php', '/logout.php', 'logout'],
];
foreach ($open as [$filename, $script, $uri, $what]) {
    pageAllowed($filename, $script, $uri) ? ok("open while gated: $what") : bad("gated, but must stay open: $what ($uri)");
}
$shut = [
    ['viewinvoice', '/viewinvoice.php', '/viewinvoice.php?id=12&m=vpnhoodverify', 'an invoice carrying m=vpnhoodverify'],
    ['viewinvoice', '/viewinvoice.php', '/viewinvoice.php?id=12&m=vpnhoodiap', 'an invoice carrying m=vpnhoodiap'],
    ['viewinvoice', '/viewinvoice.php', '/viewinvoice.php?id=12&x=/user/verify/abc', 'an invoice carrying /user/verify in its query'],
    ['viewinvoice', '/viewinvoice.php', '/viewinvoice.php?id=12&verifyemail=1', 'an invoice carrying verifyemail in its query'],
    ['viewinvoice', '/viewinvoice.php', '/viewinvoice.php/user/verify/abc?id=12', 'an invoice with /user/verify as its path info'],
    ['clientarea', '/clientarea.php', '/clientarea.php?action=invoices&m=vpnhoodverify', 'the client area carrying m=vpnhoodverify'],
    ['index', '/index.php', '/index.php?rp=/account/paymentmethods&m=vpnhoodverify', 'a route carrying m=vpnhoodverify'],
    ['index', '/index.php', '/store/vpnhood-connect?m=vpnhoodverify', 'a friendly route carrying m=vpnhoodverify'],
    ['index', '/index.php', '/index.php?rp[]=x&m=vpnhoodverify', 'a malformed route carrying m=vpnhoodverify'],
    ['index', '/index.php', '/index.php?m=vpnhoodstore', 'another addon\'s page'],
    ['index', '/index.php', '/index.php?rp=/user/verifyx', 'a route that only starts like the verification link'],
    ['index', '/index.php', '/store/vpnhood-connect?rp=/user/verify/abc', 'a route in the path and another in rp'],
    ['index', '/index.php', '/index.php/account/paymentmethods?rp=/user/verify/abc', 'a path-info route and another in rp'],
    ['index', '/index.php', '/index.php?m[]=vpnhoodverify', 'a malformed m'],
    ['index', '/index.php', '/index.php?rp=/&m=vpnhoodverify', 'the root route named in rp, carrying m=vpnhoodverify'],
    ['index', '/index.php', '/index.php?m=vpnhoodiap&action=codes', 'vpnhoodiap\'s codes page'],
    ['index', '/index.php', '/index.php?m=vpnhoodiap&action=delete-account', 'vpnhoodiap\'s deletion page'],
    ['index', '/index.php', '/index.php?rp=/user/verify/abc/def', 'the verification route with more after its token'],
    ['index', '/index.php', '/user/verify/abc/../../account/paymentmethods', 'the verification route walked out of'],
];
foreach ($shut as [$filename, $script, $uri, $what]) {
    pageAllowed($filename, $script, $uri) ? bad("open while gated, but must be gated: $what ($uri)") : ok("gated: $what");
}

$email = 'verify-hold-' . bin2hex(random_bytes(4)) . '@vpnhood.test';
$clientId = 0;

try {
    // -- a client WHMCS has not seen confirmed, created today (in scope) ------
    $add = localAPI('AddClient', [
        'firstname' => 'Verify', 'lastname' => 'Hold', 'email' => $email,
        'password2' => bin2hex(random_bytes(12)), 'country' => 'US',
        'skipvalidation' => true, 'noemail' => true,
    ]);
    if (($add['result'] ?? '') !== 'success') {
        throw new RuntimeException('AddClient failed: ' . json_encode($add));
    }
    $clientId = (int) $add['clientid'];
    VerifyGate::isEmailVerified($email) ? bad('fresh client already reads as verified') : ok('fresh client is unconfirmed');
    VerifyGate::clientInScope($clientId, $settings) ? ok('fresh client is in scope') : bad('fresh client is NOT in scope');

    $order = localAPI('AddOrder', [
        'clientid' => $clientId, 'pid' => 15, 'billingcycle' => 'onetime',
        'paymentmethod' => 'paymenthood', 'noemail' => true, 'noinvoiceemail' => true,
    ]);
    if (($order['result'] ?? '') !== 'success') {
        throw new RuntimeException('AddOrder failed: ' . json_encode($order));
    }
    $orderId = (int) $order['orderid'];
    $invoiceId = (int) ($order['invoiceid'] ?? 0);
    $invoiceId > 0 ? ok("order $orderId with unpaid invoice $invoiceId") : bad('order created without an invoice');

    // -- helpers -----------------------------------------------------------------
    VerifyGate::orderClientId($orderId) === $clientId ? ok('order resolves to its client') : bad('orderClientId mismatch');
    VerifyGate::orderClientId(0) === 0 ? ok('orderClientId(0) is 0') : bad('orderClientId(0) not 0');
    VerifyGate::pendingInvoiceId($clientId, $invoiceId) === $invoiceId ? ok('unpaid invoice is pending for its owner') : bad('owner invoice not pending');
    VerifyGate::pendingInvoiceId($clientId + 1, $invoiceId) === 0 ? ok('invoice is not pending for another client') : bad('foreign invoice leaked');
    VerifyGate::pendingInvoiceId($clientId, $invoiceId + 100000) === 0 ? ok('unknown invoice is not pending') : bad('unknown invoice pending');

    $systemUrl = rtrim((string) one($db, "SELECT value FROM tblconfiguration WHERE setting='SystemURL'")['value'], '/');
    $expected = $systemUrl . '/index.php?m=vpnhoodverify&invoice=' . $invoiceId;
    VerifyGate::gateUrl($invoiceId) === $expected ? ok("gate URL is $expected") : bad('gate URL is ' . VerifyGate::gateUrl($invoiceId));
    VerifyGate::gateUrl() === $systemUrl . '/index.php?m=vpnhoodverify' ? ok('gate URL without invoice') : bad('bare gate URL wrong');

    // -- the hold decision ----------------------------------------------------------
    // (this very script survived its own localAPI('AddOrder') above — which fires the
    // real hook — only because the decision ignores non-cart requests: case 3, literally)
    holdUrl($orderId, $invoiceId, 'cart', $clientId) === $expected ? ok('unconfirmed client on cart.php: held, redirect to the gate with the invoice') : bad('unconfirmed client was NOT held (got "' . holdUrl($orderId, $invoiceId, 'cart', $clientId) . '")');
    holdUrl($orderId, $invoiceId, 'api') === '' ? ok('same order outside the cart (API/CLI): never held') : bad('API-created order was held');
    holdUrl($orderId, $invoiceId, 'cart', $clientId + 1) === '' ? ok('cart.php with another client logged in: not held') : bad('held for a session that is not the order\'s owner');
    holdUrl($orderId, $invoiceId, 'cart', 0) === '' ? ok('cart.php with nobody logged in: not held') : bad('held without a logged-in owner');

    // -- the gate before the page runs ------------------------------------------------------
    $gate = VerifyGate::gateUrl();
    $foreignInvoiceId = (int) \WHMCS\Database\Capsule::table('tblinvoices')->where('userid', '!=', $clientId)->where('status', 'Unpaid')->value('id');
    $foreignInvoiceId > 0 ? ok("another client's unpaid invoice $foreignInvoiceId to point at") : bad('no other client\'s unpaid invoice on this WHMCS to test with');
    $held = [
        ['POST', "/viewinvoice.php?id=$invoiceId", $expected, 'the invoice\'s Pay, to the gate with the invoice'],
        ['GET', "/viewinvoice.php?id=$invoiceId", $expected, 'the invoice page, to the gate with the invoice'],
        ['POST', "/viewinvoice.php?id=$foreignInvoiceId", $gate, 'another client\'s invoice, to the bare gate'],
        ['POST', "/viewinvoice.php?id=$invoiceId&m=vpnhoodverify", $expected, 'the invoice carrying m=vpnhoodverify'],
        ['GET', '/cart.php?a=complete', $gate, 'the cart\'s finish page'],
        ['GET', '/cart.php?a=fpage', $gate, 'the cart\'s forward page'],
        ['GET', '/clientarea.php', $gate, 'the client area'],
        ['POST', '/clientarea.php?action=details', $gate, 'the client area\'s Account Details form'],
        ['GET', '/upgrade.php', $gate, 'the upgrade page'],
        ['POST', '/index.php?rp=/account/paymentmethods', $gate, 'a POST to a route'],
        ['POST', '/index.php?m=vpnhoodstore', $gate, 'a POST to another addon\'s page'],
        ['PUT', '/index.php?rp=/account/paymentmethods', $gate, 'a PUT to a route'],
        ['DELETE', '/index.php?rp=/account/paymentmethods', $gate, 'a DELETE to a route'],
        ['POST', '/index.php?rp=/user/verification/resend', $gate, 'WHMCS\'s own resend route (its banner button is hidden for a held client)'],
        ['GET', '/index.php?m=vpnhoodiap&action=codes', $gate, 'vpnhoodiap\'s codes page by GET, before that addon\'s code runs'],
        ['HEAD', '/index.php?m=vpnhoodiap&action=delete-account', $gate, 'vpnhoodiap\'s deletion page by HEAD'],
        ['GET', '/index.php?m=vpnhoodstore', $gate, 'another addon\'s page by GET'],
        ['GET', '/index.php?m[]=vpnhoodverify', $gate, 'a malformed m by GET'],
    ];
    foreach ($held as [$method, $uri, $want, $what]) {
        $got = loadTimeHold($method, $uri, $clientId);
        $got === $want ? ok("before the page: $what") : bad("not as expected before the page: $what ($method $uri gave \"$got\")");
    }
    $open = [
        ['GET', '/index.php?m=vpnhoodverify', 'the gate page'],
        ['POST', '/index.php?m=vpnhoodverify', 'the gate page\'s resend'],
        ['GET', '/index.php?m=vpnhoodiap', 'vpnhoodiap\'s page'],
        ['GET', '/index.php?rp=/user/verify/abc123', 'the verification link'],
        ['GET', '/user/verify/abc123', 'the verification link, friendly URL'],
        ['GET', '/logout.php', 'logout'],
        ['POST', '/index.php?rp=/password/reset', 'a password reset'],
        ['POST', '/index.php?rp=/login', 'signing in again'],
        ['GET', '/index.php?rp=/announcements', 'a GET of a route, left to the client-area hook'],
        ['HEAD', '/index.php?rp=/announcements', 'a HEAD of a route, left to the client-area hook'],
        ['GET', '/index.php', 'the home page, left to the client-area hook'],
        ['GET', '/index.php?rp=/account/paymentmethods&m=vpnhoodverify', 'a GET of a route carrying m=vpnhoodverify, left to the hook (which gates it: case 5)'],
    ];
    foreach ($open as [$method, $uri, $what]) {
        loadTimeHold($method, $uri, $clientId) === '' ? ok("open before the page: $what") : bad("held before the page, but must stay open: $what ($method $uri)");
    }
    loadTimeHold('POST', '/modules/gateways/callback/paymenthood.php', $clientId, 'modules/gateways/callback/paymenthood.php') === ''
        ? ok('a payment callback (not a root script) is never held') : bad('a payment callback was held');
    loadTimeHold('GET', '/cart.php?a=complete', 0) === '' ? ok('nobody signed in: the cart stays open') : bad('the cart was held with nobody signed in');

    // -- whose confirmation counts: the owner user's, not the account's contact address ------
    $otherEmail = 'verify-other-' . bin2hex(random_bytes(4)) . '@vpnhood.test';
    $other = localAPI('AddClient', [
        'firstname' => 'Verify', 'lastname' => 'Other', 'email' => $otherEmail,
        'password2' => bin2hex(random_bytes(12)), 'country' => 'US', 'skipvalidation' => true, 'noemail' => true,
    ]);
    $otherClientId = (int) ($other['clientid'] ?? 0);
    try {
        $otherUser = \WHMCS\User\User::where('email', $otherEmail)->first();
        $otherUser->setEmailVerificationCompleted();
        // the held client's Account Details point at that confirmed address (written raw: WHMCS refuses an
        // address another client holds, which an older WHMCS or a direct edit may not): still held
        \WHMCS\Database\Capsule::table('tblclients')->where('id', $clientId)->update(['email' => $otherEmail]);
        VerifyGate::isClientVerified($clientId) ? bad('a held client\'s Account Details pointed at a confirmed address opened the gate') : ok('a held client\'s Account Details pointed at a confirmed address: still held');
        loadTimeHold('GET', '/clientarea.php', $clientId) === $gate ? ok('still held before the page, too') : bad('the edited client was let through before the page');
        \WHMCS\Database\Capsule::table('tblclients')->where('id', $clientId)->update(['email' => $email]);
        // a confirmed owner who changes the account's contact address stays confirmed
        localAPI('UpdateClient', ['clientid' => $otherClientId, 'email' => 'verify-moved-' . bin2hex(random_bytes(4)) . '@vpnhood.test', 'skipvalidation' => true]);
        VerifyGate::isClientVerified($otherClientId) ? ok('a confirmed owner who changed Account Details stays confirmed') : bad('a confirmed owner was shut out by an Account Details edit');
        loadTimeHold('GET', '/clientarea.php', $otherClientId) === '' ? ok('and is not held before the page') : bad('a confirmed owner was held before the page after an Account Details edit');
        VerifyGate::ownerEmail($otherClientId) === strtolower($otherEmail) ? ok('the gate page names the owner\'s sign-in address') : bad('ownerEmail is ' . VerifyGate::ownerEmail($otherClientId));

        // -- one lookup a request: a confirmed client's page asks the database once ------------
        VerifyGate::forget();
        \WHMCS\Database\Capsule::connection()->enableQueryLog();
        \WHMCS\Database\Capsule::connection()->flushQueryLog();
        VerifyGate::isHeld($otherClientId);
        $first = count(\WHMCS\Database\Capsule::connection()->getQueryLog());
        VerifyGate::isHeld($otherClientId);
        loadTimeHold('GET', '/clientarea.php', $otherClientId);
        $again = count(\WHMCS\Database\Capsule::connection()->getQueryLog()) - $first;
        \WHMCS\Database\Capsule::connection()->disableQueryLog();
        $first > 0 && $again === 0 ? ok("the gate's lookups are made once a request ($first queries, then none)") : bad("the gate asked again: $first queries, then $again");
    } finally {
        if ($otherClientId > 0) {
            localAPI('DeleteClient', ['clientid' => $otherClientId, 'deleteusers' => true]);
        }
    }

    // -- the gate page's resend: one link every five minutes, five a day ---------------------
    $logLine = 'VpnHood! Verify: a fresh confirmation link was sent to the account owner';
    $activity = fn () => \WHMCS\Database\Capsule::table('tblactivitylog')->where('userid', $clientId)->where('description', $logLine);
    try {
        VerifyGate::resendRefusal($clientId) === '' ? ok('a first link may go') : bad('a first link was refused: ' . VerifyGate::resendRefusal($clientId));
        VerifyGate::recordResend($clientId);
        VerifyGate::resendRefusal($clientId) === 'recent' ? ok('a second link within five minutes is refused') : bad('a second link within five minutes was not refused');
        $activity()->update(['date' => date('Y-m-d H:i:s', time() - 600)]);
        VerifyGate::resendRefusal($clientId) === '' ? ok('after five minutes another may go') : bad('refused after five minutes: ' . VerifyGate::resendRefusal($clientId));
        for ($i = 0; $i < 4; $i++) {
            VerifyGate::recordResend($clientId);
        }
        $activity()->update(['date' => date('Y-m-d H:i:s', time() - 900)]);
        VerifyGate::resendRefusal($clientId) === 'daily' ? ok('a sixth link in a day is refused') : bad('a sixth link in a day was not refused: ' . VerifyGate::resendRefusal($clientId));
    } finally {
        $activity()->delete();
    }

    // -- WHMCS's banner button is hidden for a held client, kept for anyone else ---------------
    str_contains(VerifyGate::spamHintScript(true), 'btnResendVerificationEmail') ? ok('the footer script hides the banner\'s Resend for a held client') : bad('the footer script does not hide the banner\'s Resend');
    str_contains(VerifyGate::spamHintScript(false), 'btnResendVerificationEmail') ? bad('the footer script hides the banner\'s Resend for a client who is not held') : ok('the banner\'s Resend stays for a client who is not held');
    VerifyGate::forget();
    VerifyGate::isHeld($clientId) ? ok('the unconfirmed client reads as held') : bad('the unconfirmed client does not read as held');

    $user = \WHMCS\User\User::where('email', $email)->first();
    if ($user === null) {
        throw new RuntimeException('no tblusers row for ' . $email);
    }
    $user->setEmailVerificationCompleted();
    VerifyGate::forget(); // this request's lookups predate the confirmation
    VerifyGate::isEmailVerified($email) ? ok('WHMCS now reads the address as confirmed') : bad('address still unconfirmed after setEmailVerificationCompleted');
    VerifyGate::isClientVerified($clientId) ? ok('and the client\'s owner reads as confirmed') : bad('the client\'s owner still unconfirmed');
    holdUrl($orderId, $invoiceId, 'cart', $clientId) === '' ? ok('confirmed client: checkout continues') : bad('confirmed client was held');
    loadTimeHold('POST', "/viewinvoice.php?id=$invoiceId", $clientId) === '' ? ok('confirmed client\'s Pay goes on') : bad('confirmed client\'s Pay was held');
    loadTimeHold('GET', '/cart.php?a=complete', $clientId) === '' ? ok('confirmed client\'s cart goes on') : bad('confirmed client\'s cart was held');

    // an order that does not exist is let through, never held
    holdUrl(0, 0, 'cart', $clientId) === '' ? ok('unknown order: checkout continues') : bad('unknown order was held');
} catch (Throwable $e) {
    bad('exception: ' . $e->getMessage());
} finally {
    if ($clientId > 0) {
        $del = localAPI('DeleteClient', ['clientid' => $clientId, 'deleteusers' => true]);
        ($del['result'] ?? '') === 'success' ? ok('throwaway client deleted') : bad('cleanup failed: ' . json_encode($del));
    }
}

finish();
