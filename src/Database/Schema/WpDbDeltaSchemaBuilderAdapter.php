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
use Middag\Framework\Database\Contract\SchemaBuilderAdapterInterface;
use Middag\Framework\Database\Schema\SchemaBuilder;
use Middag\Framework\Exception\MiddagPersistenceException;
use Middag\WordPress\Database\WpSqlIdentifier;
use Middag\WordPress\Database\WpTableNames;
use wpdb;

/**
 * Applies a schema descriptor to WordPress through `dbDelta()`.
 *
 * `createTable()`, `addColumn()` and `addIndex()` render the whole statement of
 * the table from the {@see SchemaBuilder} and run `dbDelta($sql, false)` first.
 * When the messages hold a type change or a default change, the adapter throws
 * a {@see MiddagPersistenceException} naming the column and runs nothing, so an
 * upgrade stays additive and never alters an existing column; a type or default
 * change is the plugin's own step in `WpKernel::beforeSchemaUpgrade()`.
 * Otherwise it runs `dbDelta($sql)`.
 *
 * The existence checks use `SHOW TABLES LIKE`, `SHOW COLUMNS` and `SHOW INDEX`
 * with `$wpdb->prepare()` and `$wpdb->esc_like()`. `dropTable()` and its
 * siblings exist for a plugin's `uninstall.php`; no upgrade path calls them.
 *
 * Table names given to this adapter are logical only: {@see WpTableNames} makes
 * the physical name, and a name that already carries the prefix is prefixed again.
 *
 * @api
 */
final readonly class WpDbDeltaSchemaBuilderAdapter implements SchemaBuilderAdapterInterface
{
    private const array SIZES = [
        'tinytext' => ['text', 0], 'text' => ['text', 1], 'mediumtext' => ['text', 2], 'longtext' => ['text', 3],
        'tinyblob' => ['blob', 0], 'blob' => ['blob', 1], 'mediumblob' => ['blob', 2], 'longblob' => ['blob', 3],
    ];

    private WpSchemaSqlRenderer $renderer;

    public function __construct(
        private wpdb $wpdb,
        private WpTableNames $tables,
        private SchemaBuilder $builder,
    ) {
        $this->renderer = new WpSchemaSqlRenderer();
    }

    public function createTable(array $descriptor): void
    {
        $this->apply($descriptor);
    }

    public function addColumn(string $tableName, array $column): void
    {
        $descriptor = $this->descriptorFor($tableName);
        $columns = $descriptor['columns'] ?? [];
        $known = false;

        foreach ($columns as $existing) {
            if (($existing['name'] ?? null) === ($column['name'] ?? null)) {
                $known = true;
            }
        }

        if (!$known) {
            $columns[] = $column;
        }

        $descriptor['columns'] = $columns;
        $this->apply($descriptor);
    }

    public function addIndex(string $tableName, array $index): void
    {
        $descriptor = $this->descriptorFor($tableName);
        $indexes = $descriptor['indexes'] ?? [];
        $known = false;

        foreach ($indexes as $existing) {
            if (($existing['name'] ?? null) === ($index['name'] ?? null)) {
                $known = true;
            }
        }

        if (!$known) {
            $indexes[] = $index;
        }

        $descriptor['indexes'] = $indexes;
        $this->apply($descriptor);
    }

    public function dropTable(string $tableName): void
    {
        $this->run(sprintf('DROP TABLE IF EXISTS `%s`', $this->tables->physical($tableName)));
    }

    public function dropColumn(string $tableName, string $columnName): void
    {
        $this->assertIdentifier($columnName);
        $this->run(sprintf('ALTER TABLE `%s` DROP COLUMN `%s`', $this->tables->physical($tableName), $columnName));
    }

    public function dropIndex(string $tableName, string $indexName, array $fields = []): void
    {
        $this->assertIdentifier($indexName);
        $this->run(sprintf('ALTER TABLE `%s` DROP INDEX `%s`', $this->tables->physical($tableName), $indexName));
    }

    public function tableExists(string $tableName): bool
    {
        $physical = $this->tables->physical($tableName);
        $found = $this->wpdb->get_var($this->wpdb->prepare('SHOW TABLES LIKE %s', $this->wpdb->esc_like($physical)));

        return $found === $physical;
    }

    public function columnExists(string $tableName, string $columnName): bool
    {
        $physical = $this->tables->physical($tableName);

        if (!$this->tableExists($tableName)) {
            return false;
        }

        $found = $this->wpdb->get_var($this->wpdb->prepare(
            sprintf('SHOW COLUMNS FROM `%s` LIKE %%s', $physical),
            $this->wpdb->esc_like($columnName),
        ));

        return $found !== null && $found !== '';
    }

    public function indexExistsOnColumns(string $tableName, array $columns): bool
    {
        if (!$this->tableExists($tableName)) {
            return false;
        }

        $rows = $this->wpdb->get_results(
            sprintf('SHOW INDEX FROM `%s`', $this->tables->physical($tableName)),
            ARRAY_A,
        );

        $byIndex = [];
        foreach ($rows ?? [] as $row) {
            $byIndex[(string) $row['Key_name']][(int) $row['Seq_in_index']] = (string) $row['Column_name'];
        }

        foreach ($byIndex as $indexColumns) {
            ksort($indexColumns);

            if (array_values($indexColumns) === array_values($columns)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Throws when the declared table differs from the live one in the type or
     * the default of an existing column. It runs `dbDelta()` without executing
     * and changes nothing. {@see WpMigrationRunner} calls it on every existing
     * table before an install or an upgrade applies anything, so a change of
     * an existing column fails the run even when nothing is added beside it,
     * and the schema version does not advance.
     *
     * @internal its one caller is the runner
     *
     * @throws MiddagPersistenceException when `dbDelta()` would alter a column type or default
     */
    public function assertUnaltered(string $tableName): void
    {
        $descriptor = $this->descriptorFor($tableName);
        $this->loadUpgradeFile();

        $physical = $this->tables->physical((string) $descriptor['name']);
        $this->refuseShrink($physical, $descriptor);
        $this->refuseAlteration($physical, $this->renderer->render($descriptor, $physical, $this->wpdb->get_charset_collate()));
    }

    /**
     * Runs the table's statement when `dbDelta()` reports a column that the
     * declaration makes larger in its own family (`TEXT` to `LONGTEXT`,
     * `BLOB` to `LONGBLOB`), so the widening is applied even when nothing is
     * added beside it. The server keeps the data. Nothing runs otherwise.
     *
     * @internal its one caller is the runner
     *
     * @throws MiddagPersistenceException when `dbDelta()` would alter a column type or default
     */
    public function widen(string $tableName): void
    {
        $descriptor = $this->descriptorFor($tableName);
        $this->loadUpgradeFile();

        $physical = $this->tables->physical((string) $descriptor['name']);
        $sql = $this->renderer->render($descriptor, $physical, $this->wpdb->get_charset_collate());

        foreach (dbDelta($sql, false) as $message) {
            if (preg_match('/^Changed type of \S+ from (.+) to (.+)$/s', (string) $message, $matches) === 1
                && $this->widens($this->normaliseType($matches[1]), $this->normaliseType($matches[2]))) {
                $this->apply($descriptor);

                return;
            }
        }
    }

    /**
     * @param array<string, mixed> $descriptor
     *
     * @throws MiddagPersistenceException when `dbDelta()` would alter a column type or default
     */
    private function apply(array $descriptor): void
    {
        $this->loadUpgradeFile();

        $physical = $this->tables->physical((string) $descriptor['name']);
        $sql = $this->renderer->render($descriptor, $physical, $this->wpdb->get_charset_collate());

        $this->refuseAlteration($physical, $sql);

        $this->clearError();
        dbDelta($sql);

        if ($this->wpdb->last_error !== '') {
            throw new MiddagPersistenceException(sprintf('dbDelta() failed for %s: %s', $physical, $this->wpdb->last_error));
        }
    }

    /**
     * @throws MiddagPersistenceException when `dbDelta()` would alter a column type or default
     */
    private function refuseAlteration(string $physical, string $sql): void
    {
        $types = $this->columnTypes($sql);

        foreach (dbDelta($sql, false) as $message) {
            if ($this->isAlteration((string) $message, $types)) {
                throw new MiddagPersistenceException(sprintf(
                    "Refusing to alter an existing column of %s: %s. Apply a type or default change in the kernel's beforeSchemaUpgrade(), or revert the declaration.",
                    $physical,
                    $message,
                ));
            }
        }
    }

    /**
     * Tells whether a `dbDelta()` message reports a real type or default change.
     *
     * MariaDB and MySQL 5.7 report integer display widths and lowercase types
     * (`bigint(20)`), while MySQL 8.0.19+ omits the widths; `dbDelta()` then
     * says "Changed type" for a column that did not change. Types equal after
     * lowercasing and dropping integer display widths are not a change. The
     * length of `varchar`, `char` and `decimal` is meaningful and is kept.
     * A default change is one only when the values differ for the column's
     * type ({@see sameDefault()}).
     *
     * @param array<string, string> $types the column types by lowercase name
     */
    private function isAlteration(string $message, array $types = []): bool
    {
        if (preg_match('/^Changed type of \S+ from (.+) to (.+)$/s', $message, $matches) === 1) {
            $live = $this->normaliseType($matches[1]);
            $declared = $this->normaliseType($matches[2]);

            return $live !== $declared && !$this->widens($live, $declared);
        }

        if (preg_match('/^Changed default value of [^.\s]+\.(\S+) from (.*) to (.*)$/s', $message, $matches) === 1) {
            return !$this->sameDefault($types[strtolower($matches[1])] ?? '', $matches[2], $matches[3]);
        }

        return preg_match('/^Changed default value of /', $message) === 1;
    }

    /**
     * Whether `$declared` is a larger type of the same family as `$live`
     * (`text` to `longtext`, `blob` to `mediumblob`): a widening keeps every
     * value, so it is applied, not refused.
     */
    private function widens(string $live, string $declared): bool
    {
        $from = self::SIZES[$live] ?? null;
        $to = self::SIZES[$declared] ?? null;

        return $from !== null && $to !== null && $from[0] === $to[0] && $to[1] > $from[1];
    }

    /**
     * `dbDelta()` never makes a text or blob column smaller and reports
     * nothing when the declaration does: the column keeps its size while the
     * version would advance. The live types are read here, and a declared
     * type smaller than the live one of its family is refused.
     *
     * @param array<string, mixed> $descriptor
     *
     * @throws MiddagPersistenceException when the declaration shrinks a text or blob column
     */
    private function refuseShrink(string $physical, array $descriptor): void
    {
        $declared = $this->columnTypes($this->renderer->render($descriptor, $physical, $this->wpdb->get_charset_collate()));
        $rows = $this->wpdb->get_results(sprintf('SHOW COLUMNS FROM `%s`', $physical), ARRAY_A);

        foreach (\is_array($rows) ? $rows : [] as $row) {
            if (!\is_array($row) || !\is_string($row['Field'] ?? null) || !\is_string($row['Type'] ?? null)) {
                continue;
            }

            $name = strtolower($row['Field']);
            $live = $this->normaliseType($row['Type']);

            if (isset($declared[$name]) && $this->widens($declared[$name], $live)) {
                throw new MiddagPersistenceException(sprintf(
                    "Refusing to shrink the column %s.%s from %s to %s: dbDelta() keeps the larger type, and a smaller one may cut stored values. Declare %s, or shrink it in the kernel's beforeSchemaUpgrade().",
                    $physical,
                    $row['Field'],
                    $live,
                    $declared[$name],
                    $live,
                ));
            }
        }
    }

    /**
     * The SQL type of each column of a rendered `CREATE TABLE`, by lowercase
     * name, as `dbDelta()` reads them.
     *
     * @return array<string, string>
     */
    private function columnTypes(string $sql): array
    {
        $types = [];

        if (preg_match_all('/^\s*`?([A-Za-z_][A-Za-z0-9_]*)`?\s+([A-Za-z]+)/m', $sql, $matches, PREG_SET_ORDER) > 0) {
            foreach ($matches as [, $name, $type]) {
                $types[strtolower($name)] = strtolower($type);
            }
        }

        return $types;
    }

    /**
     * Tells whether the live default and the declared one are the same value.
     * `dbDelta()` compares the text: the server reports `0.00` for a
     * `DECIMAL(10,2)` declared `'0'`, `1.5` for a `DOUBLE` declared `'1.50'`,
     * `7` for an `INT` declared `'007'` and `2020-01-01 00:00:00` for a
     * `DATETIME` declared `'2020-01-01'`. A number is compared by value, a
     * date and time in its full form. Two equal texts are a column with no
     * default against an empty one: a change.
     */
    private function sameDefault(string $type, string $live, string $declared): bool
    {
        // dbDelta() reports a difference whose two texts are equal only for
        // a column with no default (NULL) declared with an empty one.
        if ($live === $declared) {
            return false;
        }

        $live = $this->unquote($live);
        $declared = $this->unquote($declared);

        if ($live === $declared) {
            return true;
        }

        if (\in_array($type, ['tinyint', 'smallint', 'mediumint', 'int', 'integer', 'bigint', 'decimal', 'numeric', 'float', 'double', 'real'], true)) {
            $a = $this->canonicalNumber($live);
            $b = $this->canonicalNumber($declared);

            return $a !== null && $a === $b;
        }

        if (\in_array($type, ['datetime', 'timestamp'], true)) {
            return $this->canonicalMoment($live) === $this->canonicalMoment($declared);
        }

        return false;
    }

    private function unquote(string $value): string
    {
        $value = trim($value);

        if (\strlen($value) >= 2 && $value[0] === "'" && $value[-1] === "'") {
            return str_replace("''", "'", substr($value, 1, -1));
        }

        return $value;
    }

    /**
     * A decimal number with no sign for zero, no leading zeros in the integer
     * part and no trailing zeros in the fraction; null for anything else.
     */
    private function canonicalNumber(string $value): ?string
    {
        if (preg_match('/^([+-]?)(\d*)(?:\.(\d*))?$/D', trim($value), $parts) !== 1 || ($parts[2] === '' && ($parts[3] ?? '') === '')) {
            return null;
        }

        $integer = ltrim($parts[2], '0');
        $fraction = rtrim($parts[3] ?? '', '0');
        $number = ($integer === '' ? '0' : $integer) . ($fraction === '' ? '' : '.' . $fraction);

        return $number === '0' || $parts[1] !== '-' ? $number : '-' . $number;
    }

    private function canonicalMoment(string $value): string
    {
        $value = trim($value);

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) === 1) {
            return $value . ' 00:00:00';
        }

        return (string) preg_replace('/\.0+$/', '', $value);
    }

    private function normaliseType(string $type): string
    {
        $type = strtolower(trim($type));
        $type = (string) preg_replace('/\b(tinyint|smallint|mediumint|bigint|int|integer)\s*\(\s*\d+\s*\)/', '$1', $type);
        $type = (string) preg_replace('/\binteger\b/', 'int', $type);

        return (string) preg_replace('/\s+/', ' ', $type);
    }

    /**
     * Descriptor of a table that the builder knows, found by physical name.
     *
     * @return array<string, mixed>
     *
     * @throws MiddagPersistenceException when the builder holds no such table
     */
    private function descriptorFor(string $tableName): array
    {
        $physical = $this->tables->physical($tableName);

        foreach ($this->builder->all() as $name => $descriptor) {
            if ($this->tables->physical((string) $name) === $physical) {
                return $descriptor;
            }
        }

        throw new MiddagPersistenceException(sprintf('No schema descriptor is registered for table "%s".', $tableName));
    }

    private function loadUpgradeFile(): void
    {
        if (!function_exists('dbDelta')) {
            if (!defined('ABSPATH')) {
                throw new MiddagPersistenceException('WordPress is not loaded: ABSPATH is not defined.');
            }

            require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        }
    }

    private function run(string $sql): void
    {
        $this->clearError();
        $this->wpdb->query($sql);

        if ($this->wpdb->last_error !== '') {
            throw new MiddagPersistenceException(sprintf('Schema statement failed: %s', $this->wpdb->last_error));
        }
    }

    private function clearError(): void
    {
        $this->wpdb->last_error = '';
    }

    private function assertIdentifier(string $name): void
    {
        if (!WpSqlIdentifier::isValid($name)) {
            throw new InvalidArgumentException(sprintf('Name "%s" must match [A-Za-z_][A-Za-z0-9_]{0,63}.', WpSqlIdentifier::excerpt($name)));
        }
    }
}
