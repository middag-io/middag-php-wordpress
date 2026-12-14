<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

// Stubs for the plugin-schema tests: the options lock API and dbDelta().
// Loaded with require_once by the tests that need them, never by the bootstrap,
// so a test can prove that upgrade.php is what defines dbDelta().

if (!function_exists('add_option')) {
    // Stored in $__wp_test_options; false when the option already exists.
    function add_option(string $option, mixed $value = '', string $deprecated = '', bool|string|null $autoload = 'yes'): bool
    {
        if (array_key_exists($option, $GLOBALS['__wp_test_options'] ?? [])) {
            return false;
        }

        $GLOBALS['__wp_test_options'][$option] = $value;
        $GLOBALS['__wp_test_option_autoload'][$option] = $autoload;

        return true;
    }
}

if (!function_exists('delete_option')) {
    function delete_option(string $option): bool
    {
        $existed = array_key_exists($option, $GLOBALS['__wp_test_options'] ?? []);
        unset($GLOBALS['__wp_test_options'][$option]);

        return $existed;
    }
}

if (!function_exists('dbDelta')) {
    // Records every call in $__wp_test_dbdelta and answers $__wp_test_dbdelta_messages;
    // a real run throws when $__wp_test_dbdelta_throw is set. A real run plays
    // $__wp_test_dbdelta_statements ([statement, error] pairs) on the global
    // $wpdb as wpdb::query() does: the `query` filters first, by priority, and
    // a falsy result skips the statement; then last_query and last_error. Each
    // statement that ran is added to $__wp_test_dbdelta_ran.
    function dbDelta(array|string $queries = '', bool $execute = true): array
    {
        $GLOBALS['__wp_test_dbdelta'][] = ['sql' => $queries, 'execute' => $execute];

        if ($execute && isset($GLOBALS['__wp_test_dbdelta_throw'])) {
            throw new RuntimeException((string) $GLOBALS['__wp_test_dbdelta_throw']);
        }

        if ($execute && isset($GLOBALS['__wp_test_dbdelta_statements'])) {
            $wpdb = $GLOBALS['wpdb'];

            foreach ($GLOBALS['__wp_test_dbdelta_statements'] as [$statement, $error]) {
                $filters = array_values($GLOBALS['__wp_test_filters']['query'] ?? []);
                usort($filters, static fn (array $a, array $b): int => $a['priority'] <=> $b['priority']);

                foreach ($filters as $filter) {
                    $statement = ($filter['callback'])($statement);
                }

                if (!is_string($statement) || $statement === '') {
                    continue;
                }

                $wpdb->last_query = $statement;
                $wpdb->last_error = $error;
                $GLOBALS['__wp_test_dbdelta_ran'][] = $statement;
            }
        }

        return $GLOBALS['__wp_test_dbdelta_messages'] ?? [];
    }
}
