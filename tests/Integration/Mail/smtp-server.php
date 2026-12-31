<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

// php smtp-server.php [file]: a mail server on a free port, which it prints. It takes every
// message, and answers nothing to one with the subject "silence": the connection stays
// open, as when a server hangs. With a file, it keeps there what it took.

$server = stream_socket_server('tcp://127.0.0.1:0');
echo parse_url('tcp://' . stream_socket_get_name($server, false), PHP_URL_PORT), "\n";
$clients = [];

while (true) {
    $ready = [$server, ...array_column($clients, 'socket')];
    $none = null;
    stream_select($ready, $none, $none, null);

    foreach ($ready as $socket) {
        if ($socket === $server) {
            $new = stream_socket_accept($server);
            $clients[(int) $new] = ['socket' => $new, 'data' => null];
            fwrite($new, "220 test\r\n");

            continue;
        }

        $id = (int) $socket;
        $line = fgets($socket);

        if ($line === false) {
            fclose($socket);
            unset($clients[$id]);

            continue;
        }

        if ($clients[$id]['data'] !== null) {
            $clients[$id]['data'] .= $line;

            if ($line === ".\r\n") {
                if (isset($argv[1])) {
                    file_put_contents($argv[1], $clients[$id]['data'], FILE_APPEND);
                }

                $isSilent = str_contains($clients[$id]['data'], 'Subject: silence');
                $clients[$id]['data'] = $isSilent ? '' : null;
                if (!$isSilent) {
                    fwrite($socket, "250 taken\r\n");
                }
            }

            continue;
        }

        if (str_starts_with($line, 'DATA')) {
            $clients[$id]['data'] = '';
            fwrite($socket, "354 go on\r\n");

            continue;
        }

        fwrite($socket, str_starts_with($line, 'QUIT') ? "221 bye\r\n" : "250 ok\r\n");
    }
}
