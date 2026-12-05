<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

// Stubs for the request factory tests. Each is guarded, so a definition from
// wp-stubs.php or WordPress itself wins.

// Stubbed wp_unslash(): recursive stripslashes, like WordPress.
if (!function_exists('wp_unslash')) {
    function wp_unslash(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map('wp_unslash', $value);
        }

        return is_string($value) ? stripslashes($value) : $value;
    }
}

// Stubbed did_action(): reads $__wp_test_did_action (hook => count).
if (!function_exists('did_action')) {
    function did_action(string $hook_name): int
    {
        return $GLOBALS['__wp_test_did_action'][$hook_name] ?? 0;
    }
}

// Stubbed is_ssl(): reads $__wp_test_is_ssl.
if (!function_exists('is_ssl')) {
    function is_ssl(): bool
    {
        return (bool) ($GLOBALS['__wp_test_is_ssl'] ?? false);
    }
}
