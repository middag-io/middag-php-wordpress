<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

return [
    'a repeated key is an error as any other' => [
        ['src/Database/WpdbConnectionAdapter.php', 'if ($errno === 1062 || $errno === 1586) {', 'if (false) {'],
    ],
];
