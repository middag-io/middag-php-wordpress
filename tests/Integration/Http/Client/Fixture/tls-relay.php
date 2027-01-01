<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

// In front of a `php -S` target, on the port that the tests call: it answers in
// TLS with the certificate of the tests and passes the bytes on. It is also an
// HTTP proxy, as `WP_PROXY_HOST` names one: `CONNECT host:port` is written in the
// file of the hits and opens a tunnel to the same target, whatever the host is.
// Plain HTTP is passed on as it is, so that a request that should not have left
// is seen too. It says in its error output that it listens, and why it closed a
// connection before it was open.
//
// Usage: tls-relay.php <address> <port> <upstream port> <certificate> <log> <tag>
[, $address, $port, $upstream, $certificate, $log, $tag] = $argv;

$say = static function (string $what) use ($address, $port): void {
    fwrite(STDERR, 'relay ' . $address . ':' . $port . ' ' . $what . "\n");
};

$server = @stream_socket_server('tcp://' . $address . ':' . (int) $port, $errno, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, stream_context_create(['ssl' => ['local_cert' => $certificate]]));

if ($server === false) {
    $say('cannot listen: ' . $error);

    exit(1);
}

$say('listens');

/** @var array<int, resource> $streams every open connection */
$streams = [];

/** @var array<int, resource> $other the other end of each connection, by the id of this one */
$other = [];

$open = static function ($client) use ($upstream, $log, $tag, $say): mixed {
    stream_set_timeout($client, 5);
    $first = (string) stream_socket_recvfrom($client, 8, STREAM_PEEK);

    if ($first === '') {
        $say('closed: the client sent nothing');

        return false;
    }

    if ($first === 'CONNECT ') {
        $target = explode(' ', trim((string) fgets($client)))[1] ?? '';

        while (trim((string) fgets($client)) !== '') {
            // The headers of CONNECT.
        }

        file_put_contents($log, json_encode(['tag' => $tag, 'target' => 'CONNECT ' . $target, 'host' => $target, 'authorization' => false], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND | LOCK_EX);
        fwrite($client, "HTTP/1.1 200 Connection established\r\n\r\n");
        $first = "\x16";
    }

    if ($first[0] === "\x16" && @stream_socket_enable_crypto($client, true, STREAM_CRYPTO_METHOD_TLS_SERVER) !== true) {
        $say('closed: no TLS, ' . (error_get_last()['message'] ?? 'and PHP gave no reason'));

        return false;
    }

    $target = @stream_socket_client('tcp://127.0.0.1:' . (int) $upstream, $errno, $error, 5);

    if ($target === false) {
        $say('closed: the server behind did not answer, ' . $error);
    }

    return $target;
};

while (true) {
    $read = [-1 => $server] + $streams;
    $write = null;
    $except = null;

    if (!@stream_select($read, $write, $except, 120)) {
        exit(0);
    }

    foreach ($read as $id => $stream) {
        if ($id === -1) {
            $client = @stream_socket_accept($server, 5);
            $target = $client === false ? false : $open($client);

            if ($client === false || $target === false) {
                if ($client !== false) {
                    fclose($client);
                }

                continue;
            }

            foreach ([[$client, $target], [$target, $client]] as [$end, $peer]) {
                stream_set_blocking($end, false);
                $streams[get_resource_id($end)] = $end;
                $other[get_resource_id($end)] = $peer;
            }

            continue;
        }

        if (!isset($streams[$id])) {
            continue;
        }

        // Until it is empty: what TLS already decrypted does not wake the select.
        while (is_string($bytes = @fread($stream, 8192)) && $bytes !== '') {
            stream_set_blocking($other[$id], true);
            @fwrite($other[$id], $bytes);
            stream_set_blocking($other[$id], false);
        }

        if (feof($stream)) {
            foreach ([$id, get_resource_id($other[$id])] as $end) {
                fclose($streams[$end]);
                unset($streams[$end], $other[$end]);
            }
        }
    }
}
