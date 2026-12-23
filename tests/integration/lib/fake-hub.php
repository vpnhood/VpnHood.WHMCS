<?php
/**
 * fake-hub.php — a stand-in for the Partner Hub, for connector-retry.test.sh and
 * connector-wait.test.sh. Runs ON the dev server with the PHP CLI: `php fake-hub.php <port> <dir>`.
 * Each connection takes the next step
 * of <dir>/plan.json (a JSON list; "ok" once it is empty), logs "<action> <step>" (and
 * " key=<idempotencyKey>" when the request has one) to <dir>/requests.log, and answers:
 *
 *   ok        the Hub's success envelope, advertising idempotency-v1; an order gets a made-up key
 *   ok-plain  the Hub's success envelope, advertising nothing (a Hub without idempotency-v1)
 *   hub503    the Hub's own error envelope with HTTP 503 (the Hub answered)
 *   no-credit the Hub's refusal of an order the partner's credit does not cover
 *   running   the Hub's "not yet": an earlier request with this key is still running there
 *   page503   an HTML page with HTTP 503 (a gateway, not the Hub)
 *   page403   an HTML page with HTTP 403 (a WAF block)
 *   mid503    the 503 page after 40 s (a retry still fits in the connector's 60 s)
 *   late503   the 503 page after 52 s (no retry fits)
 *   cut200    a success whose body stops short of its Content-Length, then the connection closes
 *   close     no answer: the connection closes after the request arrived
 *   hang      reads the request, then answers nothing until the client gives up
 *   stall     reads nothing and answers nothing until the client gives up (an https client's
 *             TLS handshake never finishes); logged as "? stall"
 *
 * It exits after 60 s without a connection.
 */

[, $port, $dir] = $argv;
$server = stream_socket_server("tcp://127.0.0.1:$port", $errorNumber, $errorText);
if ($server === false) {
    fwrite(STDERR, "fake-hub: $errorText\n");
    exit(1);
}

while ($connection = @stream_socket_accept($server, 60)) {
    $plan = json_decode((string) @file_get_contents("$dir/plan.json"), true) ?: [];
    $step = array_shift($plan) ?? 'ok';
    file_put_contents("$dir/plan.json", json_encode($plan));
    if ($step === 'stall') {
        file_put_contents("$dir/requests.log", "? stall\n", FILE_APPEND);
        waitForClient($connection);
        continue;
    }
    $request = json_decode(readRequestBody($connection), true) ?: [];
    $action = (string) ($request['action'] ?? '?');
    $key = isset($request['idempotencyKey']) ? ' key=' . json_encode($request['idempotencyKey']) : '';
    file_put_contents("$dir/requests.log", "$action $step$key\n", FILE_APPEND);
    if ($step === 'hang') {
        waitForClient($connection);
        continue;
    }
    if ($step === 'mid503') {
        sleep(40);
    }
    if ($step === 'late503') {
        sleep(52);
    }
    if ($step !== 'close') {
        fwrite($connection, response($step, $action));
    }
    fclose($connection);
}

/** @param resource $connection */
function waitForClient($connection): void
{
    stream_set_timeout($connection, 70);
    while (!feof($connection) && fread($connection, 8192) !== false) {
        // until the client closes
    }
    fclose($connection);
}

/** @param resource $connection */
function readRequestBody($connection): string
{
    $request = '';
    while (!str_contains($request, "\r\n\r\n")) {
        $chunk = fread($connection, 8192);
        if ($chunk === false || $chunk === '') {
            return '';
        }
        $request .= $chunk;
    }
    [$head, $body] = explode("\r\n\r\n", $request, 2);
    $length = preg_match('/^content-length:\s*(\d+)/im', $head, $match) ? (int) $match[1] : 0;
    while (strlen($body) < $length) {
        $chunk = fread($connection, 8192);
        if ($chunk === false || $chunk === '') {
            break;
        }
        $body .= $chunk;
    }
    return $body;
}

function response(string $step, string $action): string
{
    $features = "X-Vpnhood-Hub-Features: idempotency-v1\r\n";
    $keys = $action === 'order' ? ['keys' => [['upstreamOrderId' => 990001, 'accessCode' => 'FAKE-HUB-CODE', 'accessTokenId' => 'fake']]] : [];
    $success = json_encode(['success' => true, 'data' => ['action' => $action] + $keys]);
    switch ($step) {
        case 'ok':
            return httpResponse(200, 'application/json', $success, $features);
        case 'ok-plain':
            return httpResponse(200, 'application/json', $success, '');
        case 'hub503':
            return httpResponse(503, 'application/json',
                json_encode(['success' => false, 'error' => 'The Hub is busy', 'code' => 'busy']), $features);
        case 'no-credit':
            return httpResponse(402, 'application/json',
                json_encode(['success' => false, 'error' => 'Insufficient credit', 'code' => 'insufficient_credit']), $features);
        case 'running':
            return httpResponse(409, 'application/json',
                json_encode(['success' => false, 'error' => 'Still being processed', 'code' => 'in_progress']), $features);
        case 'page503':
        case 'mid503':
        case 'late503':
            return httpResponse(503, 'text/html', '<html><body><h1>503 Service Unavailable</h1></body></html>', '');
        case 'page403':
            return httpResponse(403, 'text/html', '<html><body><h1>403 Forbidden</h1></body></html>', '');
        case 'cut200':
            // the headers promise 100 bytes more than the body that comes before the close
            return "HTTP/1.1 200 Fake\r\nContent-Type: application/json\r\nContent-Length: " . (strlen($success) + 100)
                . "\r\n{$features}Connection: close\r\n\r\n" . substr($success, 0, 10);
        default:
            fwrite(STDERR, "fake-hub: unknown step $step\n");
            exit(1);
    }
}

function httpResponse(int $status, string $type, string $body, string $headers): string
{
    return "HTTP/1.1 $status Fake\r\nContent-Type: $type\r\nContent-Length: " . strlen($body) . "\r\n"
        . $headers . "Connection: close\r\n\r\n" . $body;
}
