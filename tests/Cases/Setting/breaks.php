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
    'an empty value is never an answer' => [
        ['src/Config/WpConfigResolver.php', 'if ($value !== \'\' || $allowEmpty) {', 'if ($value !== \'\') {'],
    ],
    'zero is read as absent' => [
        ['src/Config/WpConfigResolver.php', 'if ($value !== \'\' || $allowEmpty) {', 'if (!empty($value) || $allowEmpty) {'],
    ],
];
