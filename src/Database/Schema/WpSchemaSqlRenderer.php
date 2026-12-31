<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Database\Schema;

use InvalidArgumentException;
use Middag\WordPress\Database\WpSqlIdentifier;

/**
 * Renders a schema descriptor as the one `CREATE TABLE` statement `dbDelta()` parses.
 *
 * The descriptor is the framework's array shape, read from the `#[Table]`
 * attributes by the framework's `SchemaAttributeReader`. The statement follows
 * what `dbDelta()` expects: one definition per line, two spaces after
 * `PRIMARY KEY`, `KEY` and `UNIQUE KEY` for indexes, every `DEFAULT` in single
 * quotes (`dbDelta()` compares only quoted defaults), and the charset and
 * collation of `$wpdb->get_charset_collate()` at the end. Column types follow
 * the type map of the framework's MySQL schema adapter. A foreign key is
 * emitted as a plain `KEY` over its fields, never as a constraint, because
 * `dbDelta()` does not manage foreign keys.
 *
 * Every name is written into SQL text, so a name that is not a bare identifier
 * is refused, never escaped.
 *
 * @internal
 */
final class WpSchemaSqlRenderer
{
    private const int INDEX_NAME_LIMIT = 64;

    /**
     * @param array<string, mixed> $descriptor     table descriptor (`columns`, `keys`, `indexes`)
     * @param string               $physicalName   table name with the site and plugin prefixes
     * @param string               $charsetCollate value of `$wpdb->get_charset_collate()`
     *
     * @throws InvalidArgumentException when a name is not a bare identifier or an index has no columns
     */
    public function render(array $descriptor, string $physicalName, string $charsetCollate): string
    {
        $this->assertIdentifier($physicalName);

        $lines = [];
        $sequenceColumn = null;

        foreach ($descriptor['columns'] ?? [] as $column) {
            $lines[] = $this->columnDefinition($column);

            if (!empty($column['sequence'])) {
                $sequenceColumn = (string) $column['name'];
            }
        }

        // Read also when the sequence answers, so a key that names its columns in "columns" is refused.
        $declared = $this->primaryFields($descriptor);
        $primary = $sequenceColumn !== null ? [$sequenceColumn] : $declared;

        if ($primary !== []) {
            $lines[] = 'PRIMARY KEY  (' . $this->quotedList($primary) . ')';
        }

        foreach ($descriptor['keys'] ?? [] as $key) {
            $type = $key['type'] ?? null;

            if ($type === 'foreign' || $type === 'foreign-unique') {
                $lines[] = $this->keyLine($type === 'foreign-unique' ? 'UNIQUE KEY' : 'KEY', $key);
            }
        }

        foreach ($descriptor['indexes'] ?? [] as $index) {
            $lines[] = $this->keyLine(empty($index['unique']) ? 'KEY' : 'UNIQUE KEY', $index);
        }

        $sql = sprintf("CREATE TABLE %s (\n  %s\n)", $physicalName, implode(",\n  ", $lines));

        return $charsetCollate === '' ? $sql . ';' : $sql . ' ' . $charsetCollate . ';';
    }

    /**
     * @param array<string, mixed> $column
     */
    private function columnDefinition(array $column): string
    {
        $name = (string) $column['name'];
        $this->assertIdentifier($name);

        $type = $this->mapType($column);
        $parts = ['`' . $name . '`', $type];

        if (!empty($column['notnull'])) {
            $parts[] = 'NOT NULL';
        }

        if (!empty($column['sequence'])) {
            $parts[] = 'AUTO_INCREMENT';
        } elseif (isset($column['default']) && !in_array($type, ['TEXT', 'MEDIUMTEXT', 'LONGTEXT', 'BLOB', 'MEDIUMBLOB', 'LONGBLOB'], true)) {
            $parts[] = "DEFAULT '" . $this->defaultText($column) . "'";
        }

        return implode(' ', $parts);
    }

    /**
     * The text of a default, which dbDelta() compares only in single quotes,
     * numbers included. A boolean is `1` or `0`. A quote or a backslash is
     * refused: dbDelta() reads a default up to the first quote and does not
     * undo an escape, so every later comparison of the column would differ.
     *
     * @param array<string, mixed> $column
     *
     * @throws InvalidArgumentException when the default holds a quote or a backslash, or is not a scalar
     */
    private function defaultText(array $column): string
    {
        $default = $column['default'];

        if (\is_bool($default)) {
            return $default ? '1' : '0';
        }

        if (!\is_scalar($default)) {
            throw new InvalidArgumentException(sprintf('The default of column "%s" must be a scalar.', (string) ($column['name'] ?? '')));
        }

        $text = (string) $default;

        if (strpbrk($text, "'\\") !== false) {
            throw new InvalidArgumentException(sprintf('The default of column "%s" holds a quote or a backslash, which dbDelta() cannot compare; use a default without them.', (string) ($column['name'] ?? '')));
        }

        return $text;
    }

    /**
     * @param array<string, mixed> $column
     */
    private function mapType(array $column): string
    {
        $type = strtolower((string) ($column['type'] ?? 'text'));
        $length = $column['length'] ?? null;

        return match ($type) {
            // The display widths MariaDB reports, as WordPress core's own schema
            // writes them: dbDelta() compares the type text, and MySQL 8.0.17+
            // ignores a width that is the only difference.
            'int', 'integer' => sprintf('INT(%d)', $length ?? 11),
            'bigint' => 'BIGINT(20)',
            'smallint' => 'SMALLINT(6)',
            'char', 'varchar' => 'VARCHAR(' . (int) ($length ?? 255) . ')',
            // The size a column is declared with: TEXT stops at 64 KB.
            'text' => 'TEXT',
            'mediumtext' => 'MEDIUMTEXT',
            'longtext' => 'LONGTEXT',
            'float', 'number' => 'DOUBLE',
            'decimal', 'numeric' => sprintf('DECIMAL(%d,%d)', $length ?? 10, $column['decimals'] ?? 2),
            'datetime' => 'DATETIME',
            'date' => 'DATE',
            'boolean', 'bool' => 'TINYINT(1)',
            'blob', 'binary' => 'BLOB',
            'mediumblob' => 'MEDIUMBLOB',
            'longblob' => 'LONGBLOB',
            default => 'TEXT',
        };
    }

    /**
     * @param array<string, mixed> $descriptor
     *
     * @return list<string>
     */
    private function primaryFields(array $descriptor): array
    {
        foreach ($descriptor['keys'] ?? [] as $key) {
            if (($key['type'] ?? null) === 'primary') {
                $fields = $this->fieldsOf($key);

                if ($fields !== []) {
                    return $fields;
                }
            }
        }

        return [];
    }

    /**
     * @param array<string, mixed> $definition a key or an index
     */
    private function keyLine(string $keyword, array $definition): string
    {
        $name = $this->fitName((string) $definition['name']);
        $this->assertIdentifier($name);
        $fields = $this->fieldsOf($definition);

        if ($fields === []) {
            throw new InvalidArgumentException(sprintf('Key "%s" must declare at least one column.', $name));
        }

        return sprintf('%s `%s` (%s)', $keyword, $name, $this->quotedList($fields));
    }

    /**
     * Checked names, each in backticks: a reserved word (`order`, `key`) is a
     * usable column or key name, and dbDelta() strips the backticks when it
     * compares.
     *
     * @param list<string> $names
     */
    private function quotedList(array $names): string
    {
        return implode(',', array_map(static fn (string $name): string => '`' . $name . '`', $names));
    }

    /**
     * @param array<string, mixed> $definition
     *
     * @return list<string>
     */
    private function fieldsOf(array $definition): array
    {
        if (array_key_exists('columns', $definition)) {
            throw new InvalidArgumentException(sprintf('Key "%s" names its columns in "columns". Write them in "fields".', WpSqlIdentifier::excerpt((string) ($definition['name'] ?? $definition['type'] ?? ''))));
        }

        $fields = $definition['fields'] ?? [];
        $fields = is_array($fields) ? array_values(array_map('strval', $fields)) : [];

        foreach ($fields as $field) {
            $this->assertIdentifier($field);
        }

        return $fields;
    }

    private function fitName(string $name): string
    {
        if (strlen($name) <= self::INDEX_NAME_LIMIT) {
            return $name;
        }

        return substr($name, 0, self::INDEX_NAME_LIMIT - 9) . '_' . substr(hash('sha256', $name), 0, 8);
    }

    private function assertIdentifier(string $name): void
    {
        if (!WpSqlIdentifier::isValid($name)) {
            throw new InvalidArgumentException(sprintf('Name "%s" must match [A-Za-z_][A-Za-z0-9_]{0,63}.', WpSqlIdentifier::excerpt($name)));
        }
    }
}
