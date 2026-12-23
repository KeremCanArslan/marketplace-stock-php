<?php

declare(strict_types=1);

/** Starts PHP's built-in web server on a free port and stops it when $test is done. */
function withServer(string $secret, Closure $test): void
{
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $address = stream_socket_get_name($socket, false);
    fclose($socket);

    $log = tempnam(sys_get_temp_dir(), 'marketplace-stock-');
    $server = proc_open(
        [PHP_BINARY, '-S', $address, '-t', dirname(__DIR__) . '/public'],
        [['file', '/dev/null', 'r'], ['file', $log, 'w'], ['file', $log, 'w']],
        $pipes,
        null,
        ['SHOPIFY_WEBHOOK_SECRET' => $secret] + getenv(),
    );
    try {
        $deadline = microtime(true) + 5;
        while (!str_contains(file_get_contents($log), 'started')) {
            if (microtime(true) > $deadline) {
                throw new RuntimeException('Web server did not start: ' . file_get_contents($log));
            }
            usleep(10_000);
        }
        $test("http://$address/shopify-orders.php");
    } finally {
        proc_terminate($server);
        proc_close($server);
        unlink($log);
    }
}

/** @return array{int, array<string, mixed>} status code and decoded body */
function request(string $url, string $body, ?string $signature, string $method = 'POST'): array
{
    $headers = ['Content-Type: application/json'];
    if ($signature !== null) {
        $headers[] = "X-Shopify-Hmac-Sha256: $signature";
    }
    $response = fopen($url, 'r', false, stream_context_create(['http' => [
        'method' => $method, 'header' => $headers, 'content' => $body, 'ignore_errors' => true, 'timeout' => 5,
    ]]));
    $statusLine = stream_get_meta_data($response)['wrapper_data'][0];

    return [(int) explode(' ', $statusLine)[1], json_decode(stream_get_contents($response), true)];
}

test('webhook over HTTP: signature, method, bad payloads, first and second delivery', function (): void {
    $db = resetDatabase(['IPOD-01' => 10]);
    $secret = bin2hex(random_bytes(16));
    $sign = fn (string $body): string => base64_encode(hash_hmac('sha256', $body, $secret, true));
    // Spaces and the escaped slash are deliberate: encoding this again gives other bytes.
    $body = '{ "id": 820982911946154508, "note": "a\/b", "line_items": [ {"sku": "IPOD-01", "quantity": 2} ] }';

    withServer($secret, function (string $url) use ($db, $sign, $body): void {
        check(401, request($url, $body, null)[0], 'no signature');
        check(401, request($url, $body, $sign("$body "))[0], 'wrong signature');
        check(405, request($url, '', null, 'GET')[0], 'GET');
        foreach (['{"id": 1', '"text"', '{"id": 1}', '{"line_items": [{"sku": "A", "quantity": 1}]}',
            '{"id": 1, "line_items": [{"sku": "A"}]}', '{"id": 1, "line_items": [{"quantity": 1}]}'] as $bad) {
            check(400, request($url, $bad, $sign($bad))[0], "payload $bad");
        }
        check(0, countRows($db, 'orders'), 'orders after refused requests');

        check([200, ['status' => 'reserved', 'duplicate' => false]], request($url, $body, $sign($body)), 'first');
        check([200, ['status' => 'reserved', 'duplicate' => true]], request($url, $body, $sign($body)), 'second');
        check([1, 8], [countRows($db, 'orders'), available($db, 'IPOD-01')], 'orders and stock');
        check(2, countRows($db, 'channel_updates'), 'updates are queued, not sent');

        $noSku = '{"id": 2, "line_items": [{"sku": null, "quantity": 1}]}';
        check([200, ['status' => 'unknown_sku', 'duplicate' => false]], request($url, $noSku, $sign($noSku)), 'no SKU');
    });

    withServer('', function (string $url) use ($body): void {
        $signature = base64_encode(hash_hmac('sha256', $body, '', true));
        check([500, ['error' => 'Internal error']], request($url, $body, $signature), 'server without a secret');
    });
});
