<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

// The host of the emitter kit's child web server: the WordPress function the
// emitter reads for its status line, as WordPress defines it
// (wp-includes/load.php), and nothing that needs a request.

if (!\function_exists('wp_get_server_protocol')) {
    function wp_get_server_protocol(): string
    {
        $protocol = $_SERVER['SERVER_PROTOCOL'] ?? '';

        return \in_array($protocol, ['HTTP/1.1', 'HTTP/2', 'HTTP/2.0', 'HTTP/3'], true) ? $protocol : 'HTTP/1.0';
    }
}
