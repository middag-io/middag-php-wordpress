<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

// php call-server.php <file> <certificate>: a proxy on a free port, which it prints. It takes
// every site for itself, answers "ok" to every
// request and writes its path in the file, a line for each.

$server = stream_socket_server('tcp://127.0.0.1:0', $code, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, stream_context_create(['ssl' => ['local_cert' => $argv[2]]]));
echo parse_url('tcp://' . stream_socket_get_name($server, false), PHP_URL_PORT), "\n";

$path = static function ($socket): string {
    $path = explode(' ', (string) fgets($socket))[1] ?? '';

    while (trim((string) fgets($socket)) !== '') {
        // The headers are not of interest.
    }

    return $path;
};

while (true) {
    $socket = @stream_socket_accept($server, -1);

    if ($socket === false) {
        continue;
    }

    $path($socket);
    fwrite($socket, "HTTP/1.1 200 Connection established\r\n\r\n");

    if (stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_SERVER) === true) {
        file_put_contents($argv[1], $path($socket) . "\n", FILE_APPEND);
        fwrite($socket, "HTTP/1.1 200 OK\r\nContent-Length: 2\r\nConnection: close\r\n\r\nok");
    }

    fclose($socket);
}
