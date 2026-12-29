<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

return [
    'a wait that was asked for is lost' => [
        'by' => ['w10'],
        ['src/Bus/WpActionSchedulerTransport.php', '$delay = $delayMs > 0 ? (int) ceil($delayMs / 1000) : 0;', '$delay = 0;'],
    ],
];
