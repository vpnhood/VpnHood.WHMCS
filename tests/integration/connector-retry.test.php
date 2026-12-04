<?php
/**
 * connector-retry.test.php — the connector's one retry of a Hub call the Hub never answered,
 * case by case, against lib/fake-hub.php. Runs ON the dev server, uploaded and driven by
 * connector-retry.test.sh, which starts the fake Hub for each case (or starts it late, or not at
 * all) and writes its plan. Nothing is ordered or spent: no real Hub is called.
 *
 * Usage: php connector-retry.test.php <case> <hub base URL> <dir>; prints a JSON report.
 */

require __DIR__ . '/lib/common.php';
require_once __DIR__ . '/connector/HubClient.php';

use WHMCS\Database\Capsule;
use WHMCS\Module\Server\VpnHoodPartner\HubApiException;
use WHMCS\Module\Server\VpnHoodPartner\HubClient;

const FEATURES_SETTING = 'VpnHoodPartnerHubFeatures';
const RETRY_NOTE = 'tried twice';
const KEYED = ['idempotencyKey' => 'retry-test-key'];
const KEY_LOGGED = ' key="retry-test-key"';

[, $case, $base, $dir] = $argv;

// The connector keeps one record of what "its" Hub supports; this run's own API key makes every
// earlier record count as unknown, and the dev connector's own record is put back at the end.
$savedFeatures = Capsule::table('tblconfiguration')->where('setting', FEATURES_SETTING)->value('value');
$firstLogId = (int) Capsule::table('tblactivitylog')->max('id');
// Certificates are checked only where the case is about one; the fake Hub speaks no TLS.
$client = new HubClient($base, 'retry-test-' . bin2hex(random_bytes(4)), 'secret', false, $case !== 'cert-refused');

final class Outcome
{
    public array $data = [];
    public ?HubApiException $error = null;
    public float $seconds = 0;
}

function attempt(HubClient $client, string $action, array $params = []): Outcome
{
    global $dir;
    touch("$dir/started"); // the "late" fake Hub counts from here, after WHMCS has booted
    $outcome = new Outcome();
    $start = microtime(true);
    try {
        $outcome->data = $client->call($action, $params);
    } catch (HubApiException $e) {
        $outcome->error = $e;
    }
    $outcome->seconds = microtime(true) - $start;
    return $outcome;
}

/** "<action> <step>" for each request the fake Hub got. */
function requests(string $dir): array
{
    $log = @file_get_contents("$dir/requests.log");
    return $log ? explode("\n", trim($log)) : [];
}

function retryLogged(int $afterId, string $action): bool
{
    return Capsule::table('tblactivitylog')->where('id', '>', $afterId)
        ->where('description', 'like', 'VpnHood Partner: the Hub call "' . $action . '" failed%')->exists();
}

function expect(bool $condition, string $message, $detail = null): void
{
    $condition ? ok($message) : bad($message . ($detail !== null ? ' — ' . json_encode($detail) : ''));
}

function expectSuccess(Outcome $outcome, string $action): void
{
    expect($outcome->error === null && ($outcome->data['action'] ?? '') === $action, "$action succeeded",
        $outcome->error ? $outcome->error->getMessage() : $outcome->data);
}

/** A failure the Hub never answered, given up after one attempt or two. */
function expectFailure(Outcome $outcome, bool $retried): void
{
    if ($outcome->error === null) {
        bad('the call failed — it succeeded');
        return;
    }
    $note = str_contains($outcome->error->getMessage(), RETRY_NOTE);
    expect($note === $retried, $retried ? 'the error says it tried twice' : 'the error does not claim a retry',
        $outcome->error->getMessage());
}

try {
    switch ($case) {
        case 'late-server':
            // The fake Hub starts 1.5 s after the first attempt: the connection is refused, so
            // nothing was sent and even an order to a Hub of unknown features goes again.
            $outcome = attempt($client, 'order');
            expectSuccess($outcome, 'order');
            expect(requests($dir) === ['order ok'], 'the Hub got the order once', requests($dir));
            expect($outcome->seconds >= 3, 'the retry waited 3 s', $outcome->seconds);
            expect(retryLogged($firstLogId, 'order'), 'the retry is in the activity log');
            break;

        case 'no-server':
            $outcome = attempt($client, 'getProducts');
            expectFailure($outcome, true);
            expect($outcome->error && !$outcome->error->wasSent() && !$outcome->error->hubAnswered(),
                'the error says nothing was sent and the Hub did not answer');
            expect($outcome->seconds >= 3 && $outcome->seconds < 8, 'two refused attempts took about 3 s', $outcome->seconds);
            break;

        case 'tls-stall':
            // What the partner saw: the connection to the Hub's address never finished opening.
            $outcome = attempt($client, 'order');
            expectFailure($outcome, true);
            expect($outcome->error && !$outcome->error->wasSent(), 'a stalled TLS handshake counts as nothing sent',
                $outcome->error ? $outcome->error->getMessage() : null);
            expect(requests($dir) === ['? stall', '? stall'], 'two connections, no third', requests($dir));
            expect($outcome->seconds >= 22 && $outcome->seconds < 28, 'two 10 s connect timeouts and the pause', $outcome->seconds);
            break;

        case 'page-then-ok':
            $outcome = attempt($client, 'renew');
            expectSuccess($outcome, 'renew');
            expect(requests($dir) === ['renew page503', 'renew ok'], 'a renewal after a gateway 503 is sent again', requests($dir));
            break;

        case 'page-twice':
            $outcome = attempt($client, 'terminate');
            expectFailure($outcome, true);
            expect($outcome->error && $outcome->error->getHttpStatus() === 503
                && str_contains($outcome->error->getMessage(), 'Invalid response from Hub (HTTP 503)'),
                'the error names the 503 page', $outcome->error ? $outcome->error->getMessage() : null);
            expect(requests($dir) === ['terminate page503', 'terminate page503'], 'two attempts, no third', requests($dir));
            break;

        case 'late-page':
            $outcome = attempt($client, 'getProducts');
            expectFailure($outcome, false);
            expect($outcome->error && $outcome->error->getHttpStatus() === 503, 'the 503 page arrived');
            expect(requests($dir) === ['getProducts late503'], 'no retry when the first attempt used most of the 60 s', requests($dir));
            break;

        case 'budget':
            // The 503 page comes after 40 s; the retry gets what is left of the 60 s, not 60 more.
            $outcome = attempt($client, 'getProducts');
            expectFailure($outcome, true);
            expect(requests($dir) === ['getProducts mid503', 'getProducts hang'], 'the retry went out', requests($dir));
            expect($outcome->seconds >= 56 && $outcome->seconds < 63, 'the whole call ended near its 60 s', $outcome->seconds);
            break;

        case 'cut-200':
            $outcome = attempt($client, 'getProducts');
            expectSuccess($outcome, 'getProducts');
            expect(requests($dir) === ['getProducts cut200', 'getProducts ok'], 'an answer cut short is sent again', requests($dir));
            break;

        case 'cert-refused':
            $outcome = attempt($client, 'getProducts');
            expectFailure($outcome, false);
            // 60: CURLE_PEER_FAILED_VERIFICATION, a name PHP does not define
            expect($outcome->error && $outcome->error->getCurlError() === 60 && $outcome->seconds < 3,
                'a certificate the client refuses is not tried again',
                $outcome->error ? [$outcome->error->getMessage(), $outcome->seconds] : null);
            break;

        case 'hub-error':
            $outcome = attempt($client, 'getProducts');
            expectFailure($outcome, false);
            expect($outcome->error && $outcome->error->hubAnswered() && $outcome->error->getErrorCode() === 'busy',
                "the Hub's own error comes back as it is");
            expect(requests($dir) === ['getProducts hub503'], "the Hub's own 503 is not retried", requests($dir));
            expect(!retryLogged($firstLogId, 'getProducts'), 'no retry is logged');
            break;

        case 'order-unknown-hub':
            $outcome = attempt($client, 'order', KEYED);
            expectFailure($outcome, false);
            expect(requests($dir) === ['order page503' . KEY_LOGGED],
                'an order that may have run is not sent again while the Hub has not said it takes the key', requests($dir));
            break;

        case 'order-plain-hub':
            expectSuccess(attempt($client, 'getBalance'), 'getBalance');
            $outcome = attempt($client, 'order', KEYED);
            expectFailure($outcome, false);
            expect(requests($dir) === ['getBalance ok-plain', 'order page503' . KEY_LOGGED],
                'an order that may have run is not sent again to a Hub without idempotency-v1', requests($dir));
            break;

        case 'order-keyed-hub':
            expectSuccess(attempt($client, 'getBalance'), 'getBalance');
            $outcome = attempt($client, 'order', KEYED);
            expectSuccess($outcome, 'order');
            expect(requests($dir) === ['getBalance ok', 'order page503' . KEY_LOGGED, 'order ok' . KEY_LOGGED],
                'a keyed order after a gateway 503 goes again, with the same key, to a Hub with idempotency-v1', requests($dir));
            break;

        case 'order-without-key':
            expectSuccess(attempt($client, 'getBalance'), 'getBalance');
            $outcome = attempt($client, 'order');
            expectFailure($outcome, false);
            expect(requests($dir) === ['getBalance ok', 'order page503'],
                'an order without its key is not sent again, even to a Hub with idempotency-v1', requests($dir));
            break;

        case 'key-not-string':
            expectSuccess(attempt($client, 'getBalance'), 'getBalance');
            $outcome = attempt($client, 'order', ['idempotencyKey' => true]);
            expectFailure($outcome, false);
            expect(requests($dir) === ['getBalance ok', 'order page503 key=true'],
                'an order whose key is not a string is not sent again', requests($dir));
            break;

        case 'no-answer':
            $outcome = attempt($client, 'getProducts');
            expectSuccess($outcome, 'getProducts');
            expect(requests($dir) === ['getProducts close', 'getProducts ok'],
                'a read whose connection closed without an answer is sent again', requests($dir));
            break;

        case 'no-answer-order':
            $outcome = attempt($client, 'order', KEYED);
            expectFailure($outcome, false);
            expect($outcome->error && $outcome->error->wasSent(), 'the error says the request was sent');
            expect(requests($dir) === ['order close' . KEY_LOGGED],
                'an order with no answer is not sent again to a Hub of unknown features', requests($dir));
            break;

        case 'waf-page':
            $outcome = attempt($client, 'getProducts');
            expectFailure($outcome, false);
            expect(requests($dir) === ['getProducts page403'], 'a 403 page is not retried', requests($dir));
            break;

        case 'suspend-page':
            $outcome = attempt($client, 'suspend');
            expectFailure($outcome, false);
            expect(requests($dir) === ['suspend page503'],
                'a suspend that may have run is not sent again (it could undo a later unsuspend)', requests($dir));
            break;

        case 'action-wins':
            $outcome = attempt($client, 'getProducts', ['action' => 'order']);
            expectSuccess($outcome, 'getProducts');
            expect(requests($dir) === ['getProducts ok'], 'the action named is the one sent, whatever the parameters hold', requests($dir));
            break;

        default:
            bad("unknown case $case");
    }
} finally {
    if ($savedFeatures === null) {
        Capsule::table('tblconfiguration')->where('setting', FEATURES_SETTING)->delete();
    } else {
        Capsule::table('tblconfiguration')->where('setting', FEATURES_SETTING)->update(['value' => $savedFeatures]);
    }
}
finish();
