<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Database\Schema;

use wpdb;

/**
 * A wpdb whose catalogue answers the SHOW statements of the schema adapter.
 *
 * `$tables` maps a physical table name to `['columns' => list<string>,
 * 'indexes' => array<string, list<string>>]`.
 *
 * @internal
 */
class FakeSchemaWpdb extends wpdb
{
    public string $usermeta = 'wp_usermeta';

    /** @var array<string, array{columns: list<string>, indexes: array<string, list<string>>}> */
    public array $tables = [];

    public function get_var(?string $query = null, int $x = 0, int $y = 0): ?string
    {
        $this->calls[] = ['method' => 'get_var', 'args' => [$query, $x, $y]];

        // The stub prepare() quotes and slashes a value as wpdb does: unquote,
        // unslash the literal, then unslash the esc_like() pattern.
        if (preg_match('/^SHOW TABLES LIKE (\S+)$/', $query, $m) === 1) {
            $name = stripslashes(stripslashes(trim($m[1], "'")));

            return isset($this->tables[$name]) ? $name : null;
        }

        if (preg_match('/^SHOW COLUMNS FROM `([^`]+)` LIKE (\S+)$/', $query, $m) === 1) {
            $column = stripslashes(stripslashes(trim($m[2], "'")));

            return in_array($column, $this->tables[$m[1]]['columns'] ?? [], true) ? $column : null;
        }

        if ($this->optionStatement((string) $query, $value)) {
            return $value;
        }

        return null;
    }

    public function get_results(?string $query = null, string $output = 'OBJECT'): ?array
    {
        $this->calls[] = ['method' => 'get_results', 'args' => [$query, $output]];

        if (preg_match('/^SHOW INDEX FROM `([^`]+)`$/', $query, $m) !== 1) {
            return null;
        }

        $rows = [];
        foreach ($this->tables[$m[1]]['indexes'] ?? [] as $name => $columns) {
            foreach (array_values($columns) as $position => $column) {
                $rows[] = ['Key_name' => $name, 'Seq_in_index' => (string) ($position + 1), 'Column_name' => $column];
            }
        }

        return $rows;
    }
}
