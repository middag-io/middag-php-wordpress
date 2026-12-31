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
use Middag\WordPress\Database\DdlGuard;
use Middag\WordPress\Database\WpDatabaseError;
use Middag\WordPress\Database\WpSqlIdentifier;
use Middag\WordPress\Database\WpTableNames;
use Middag\WordPress\Exception\WpTransactionOpenException;
use Middag\WordPress\Support\HookSupport;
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
 * `dbDelta()` runs its statements one after the other and checks none of
 * them, and each query clears the error of the one before. While it runs, the
 * adapter watches the `query` filter, which WordPress applies before each
 * query clears the previous error, and throws a
 * {@see MiddagPersistenceException} with the first statement that failed and
 * its error. A failed read of `dbDelta()` itself (`DESCRIBE` or `SHOW` of a
 * table it is about to create) is not a failure.
 *
 * `dbDelta()` compares a column default as text and sets it again when the
 * texts differ, so a `DOUBLE` declared `'1.50'` that the server reports as
 * `1.5` would be set on every run. A default the adapter finds equal by value
 * (the same check that refuses a real default change) is not sent: the
 * adapter drops that `ALTER COLUMN ... SET DEFAULT` statement through the same
 * filter. The messages `dbDelta()` returns still list it, because they are
 * built before any statement runs.
 *
 * The existence checks use `SHOW TABLES LIKE`, `SHOW COLUMNS` and `SHOW INDEX`
 * with `$wpdb->prepare()` and `$wpdb->esc_like()`. `dropTable()` and its
 * siblings exist for a plugin's `uninstall.php`; no upgrade path calls them.
 *
 * Every statement that changes a table is refused with a
 * {@see WpTransactionOpenException} while a transaction is open, of this plugin
 * or of another one: the server would save it. In the uninstall of the plugin,
 * which asks before its first step, it is sent with a warning.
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

    /**
     * The index is looked for first, by its name: one that does not exist is no
     * error, and one over other columns is refused before anything is dropped.
     */
    public function dropIndex(string $tableName, string $indexName, array $fields): void
    {
        $this->assertIdentifier($indexName);

        if ($fields === []) {
            throw new MiddagPersistenceException(sprintf('To drop the index "%s" of the table "%s", say its columns too.', $indexName, $tableName));
        }

        if (!$this->tableExists($tableName)) {
            return;
        }

        $this->clearError();
        $found = array_change_key_case($this->indexes($tableName))[strtolower($indexName)] ?? null;

        if ($this->wpdb->last_error !== '') {
            throw new MiddagPersistenceException(sprintf('The indexes of the table "%s" could not be read: %s', $tableName, WpDatabaseError::text($this->wpdb)));
        }

        if ($found === null) {
            return;
        }

        if (array_map(strtolower(...), $found) !== array_map(strtolower(...), array_values($fields))) {
            throw new MiddagPersistenceException(sprintf('The index "%s" of the table "%s" covers (%s), and not (%s): nothing was dropped.', $indexName, $tableName, implode(', ', $found), implode(', ', $fields)));
        }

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

        return in_array(array_values($columns), $this->indexes($tableName), true);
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
        $columns = $this->declaredColumns($sql);

        foreach (dbDelta($sql, false) as $message) {
            $change = $this->change((string) $message, $columns);

            if ($change !== null && $change[0] === 'type'
                && $this->widens($this->normaliseType($change[2]), $this->normaliseType($change[3]))) {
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

        $sameDefaults = $this->refuseAlteration($physical, $sql);

        $this->clearError();
        $this->runDbDelta($sql, $physical, $sameDefaults);
    }

    /**
     * Runs `dbDelta($sql)` and throws with the first statement that failed.
     * WordPress applies the `query` filter before each query clears the error
     * of the previous one, so the filter reads that error first; the error of
     * the last statement is read after the run. The `SET DEFAULT` of a
     * column in `$sameDefaults` is dropped: its default is already the
     * declared one.
     *
     * @param list<string> $sameDefaults lowercase names of the columns whose default only reads differently
     *
     * @throws MiddagPersistenceException when a statement of the run failed
     */
    private function runDbDelta(string $sql, string $physical, array $sameDefaults): void
    {
        $this->look($physical);
        $failure = null;
        $watch = function (mixed $query) use (&$failure, $physical, $sameDefaults): mixed {
            $failure ??= $this->failedStatement();

            return \is_string($query) && $this->isSameDefault($query, $physical, $sameDefaults) ? '' : $query;
        };

        HookSupport::addFilter('query', $watch, PHP_INT_MAX);

        try {
            dbDelta($sql);
        } finally {
            HookSupport::removeFilter('query', $watch, PHP_INT_MAX);
        }

        $failure ??= $this->failedStatement();

        if ($failure !== null) {
            throw new MiddagPersistenceException(sprintf('dbDelta() failed for %s: %s (statement: %s)', $physical, $failure[1], $failure[0]));
        }
    }

    /**
     * The last query and its error, when it failed and is not a read of
     * `dbDelta()` itself; null otherwise.
     *
     * @return null|array{0: string, 1: string}
     */
    private function failedStatement(): ?array
    {
        $query = $this->wpdb->last_query;

        if ($this->wpdb->last_error === '' || preg_match('/^\s*(DESCRIBE|SHOW)\b/i', $query) === 1) {
            return null;
        }

        return [$query, WpDatabaseError::text($this->wpdb)];
    }

    /**
     * Whether `$query` is the `SET DEFAULT` that `dbDelta()` writes for a
     * column of `$sameDefaults` on this table.
     *
     * @param list<string> $sameDefaults
     */
    private function isSameDefault(string $query, string $physical, array $sameDefaults): bool
    {
        return preg_match('/^ALTER TABLE (\S+) ALTER COLUMN `([^`]+)` SET DEFAULT /', $query, $matches) === 1
            && $matches[1] === $physical
            && \in_array(strtolower($matches[2]), $sameDefaults, true);
    }

    /**
     * Throws on a real type or default change, and returns the columns whose
     * default `dbDelta()` reports as changed only because the server writes
     * the same value another way.
     *
     * @return list<string> lowercase column names
     *
     * @throws MiddagPersistenceException when `dbDelta()` would alter a column type or default
     */
    private function refuseAlteration(string $physical, string $sql): array
    {
        $columns = $this->declaredColumns($sql);
        $sameDefaults = [];

        foreach (dbDelta($sql, false) as $message) {
            $message = (string) $message;

            if ($this->isAlteration($message, $columns)) {
                throw new MiddagPersistenceException(sprintf(
                    "Refusing to alter an existing column of %s: %s. Apply a type or default change in the kernel's beforeSchemaUpgrade(), or revert the declaration.",
                    $physical,
                    $message,
                ));
            }

            $change = $this->change($message, $columns);

            if ($change !== null && $change[0] === 'default') {
                $sameDefaults[] = $change[1];
            }
        }

        return $sameDefaults;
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
     * @param array<string, array{type: string, base: string, default: ?string}> $columns the declared columns by lowercase name
     */
    private function isAlteration(string $message, array $columns): bool
    {
        $change = $this->change($message, $columns);

        if ($change === null) {
            return preg_match('/^Changed default value of /', $message) === 1;
        }

        [$kind, $column, $live, $declared] = $change;

        if ($kind === 'type') {
            $live = $this->normaliseType($live);
            $declared = $this->normaliseType($declared);

            return $live !== $declared && !$this->widens($live, $declared);
        }

        return !$this->sameDefault($columns[$column]['base'] ?? '', $live, $declared);
    }

    /**
     * Reads a "Changed type" or "Changed default value" message of
     * `dbDelta()` as the kind, the lowercase column, the live value and the
     * declared one. The message is `... from <live> to <declared>`, and
     * either value may hold " to " (an `ENUM` member, a text default): the
     * declared value is the one of the statement, so the message is split
     * where it ends with it. A message that does not end with it is split at
     * its last " to ".
     *
     * @param array<string, array{type: string, base: string, default: ?string}> $columns
     *
     * @return null|array{0: 'default'|'type', 1: string, 2: string, 3: string}
     */
    private function change(string $message, array $columns): ?array
    {
        if (preg_match('/^Changed (type|default value) of [^.\s]+\.(\S+) from (.*)$/s', $message, $matches) !== 1) {
            return null;
        }

        $kind = $matches[1] === 'type' ? 'type' : 'default';
        $column = strtolower($matches[2]);
        $rest = $matches[3];
        $declared = $kind === 'type' ? ($columns[$column]['type'] ?? null) : ($columns[$column]['default'] ?? null);

        if ($declared !== null && str_ends_with($rest, ' to ' . $declared)) {
            return [$kind, $column, substr($rest, 0, -\strlen(' to ' . $declared)), $declared];
        }

        $at = strrpos($rest, ' to ');

        if ($at === false) {
            return null;
        }

        return [$kind, $column, substr($rest, 0, $at), substr($rest, $at + 4)];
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
        return array_map(static fn (array $column): string => $column['base'], $this->declaredColumns($sql));
    }

    /**
     * Each column of a rendered `CREATE TABLE`, by lowercase name, read as
     * `dbDelta()` reads it: the type text up to the first space (with
     * ` unsigned`), its lowercase base type, and the text of the first
     * quoted `DEFAULT`, null when there is none. Only the lines the renderer
     * starts with a backtick are columns; the key lines start with a keyword.
     *
     * @return array<string, array{type: string, base: string, default: ?string}>
     */
    private function declaredColumns(string $sql): array
    {
        $columns = [];

        foreach (explode("\n", $sql) as $line) {
            $line = trim($line, " \t\n\r\0\x0B,");

            if (preg_match('/^`([A-Za-z_][A-Za-z0-9_]*)` ([^ ]*(?: unsigned)?)/i', $line, $matches) !== 1) {
                continue;
            }

            $default = preg_match("/ DEFAULT '(.*?)'/i", $line, $quoted) === 1 ? $quoted[1] : null;
            $base = preg_match('/^[A-Za-z]+/', $matches[2], $word) === 1 ? strtolower($word[0]) : '';

            $columns[strtolower($matches[1])] = ['type' => $matches[2], 'base' => $base, 'default' => $default];
        }

        return $columns;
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
     * part and no trailing zeros in the fraction; null for anything else. An
     * exponent is applied first, so `1e3`, `1.0E+3` and `1000` are one
     * number: PHP writes a large or small float with one (`1.0E+25`), and a
     * `DOUBLE` may be declared so.
     */
    private function canonicalNumber(string $value): ?string
    {
        if (preg_match('/^([+-]?)(\d*)(?:\.(\d*))?(?:[eE]([+-]?\d{1,3}))?$/D', trim($value), $parts, PREG_UNMATCHED_AS_NULL) !== 1
            || ($parts[2] === '' && ($parts[3] ?? '') === '')) {
            return null;
        }

        $digits = $parts[2] . ($parts[3] ?? '');
        $point = \strlen($parts[2]) + (int) ($parts[4] ?? 0);

        if ($point < 0) {
            $digits = str_repeat('0', -$point) . $digits;
            $point = 0;
        }

        $digits = str_pad($digits, $point, '0');
        $integer = ltrim(substr($digits, 0, $point), '0');
        $fraction = rtrim(substr($digits, $point), '0');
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

    /**
     * The columns of each index of a table, in their order, by the name of the
     * index. An expression has no name of a column, and is an empty text.
     *
     * @return array<string, list<string>>
     */
    private function indexes(string $tableName): array
    {
        $rows = $this->wpdb->get_results(sprintf('SHOW INDEX FROM `%s`', $this->tables->physical($tableName)), ARRAY_A);
        $byIndex = [];

        foreach ($rows ?? [] as $row) {
            $byIndex[(string) $row['Key_name']][(int) $row['Seq_in_index']] = (string) $row['Column_name'];
        }

        return array_map(static function (array $columns): array {
            ksort($columns);

            return array_values($columns);
        }, $byIndex);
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
        $this->look($sql);
        $this->clearError();
        $this->wpdb->query($sql);

        if ($this->wpdb->last_error !== '') {
            throw new MiddagPersistenceException(sprintf('Schema statement failed: %s', WpDatabaseError::text($this->wpdb)));
        }
    }

    /**
     * @throws WpTransactionOpenException when a transaction is open: nothing was sent
     */
    private function look(string $what): void
    {
        DdlGuard::look($this->wpdb, $this->tables->pluginPrefix(), sprintf('The change of the tables (%s)', $what));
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
