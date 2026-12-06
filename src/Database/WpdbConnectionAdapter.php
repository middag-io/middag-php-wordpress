<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Database;

use InvalidArgumentException;
use Middag\Framework\Database\Contract\ConnectionAdapterInterface;
use Middag\Framework\Database\Contract\SqlDialectInterface;
use Middag\Framework\Database\Enum\Capability;
use Middag\Framework\Exception\MiddagPersistenceException;
use Middag\WordPress\Exception\WordPressDatabaseException;
use stdClass;
use Throwable;
use wpdb;

/**
 * WordPress database adapter — wraps the global `$wpdb` behind the framework
 * {@see ConnectionAdapterInterface} seam.
 *
 * This is the only object in the WordPress adapter that knows about `$wpdb`.
 * Everything above it (query builders, repositories, domain) depends on the
 * framework contract, never on `$wpdb` directly, so the same code runs unchanged
 * on every host.
 *
 * Records and conditions are plain assoc arrays at this boundary; rows come back
 * as assoc arrays (`ARRAY_A`). Mapping rows to domain entities happens above, in
 * repositories.
 *
 * The record helpers (`insert()`, `update()`, `delete()`, `find()`, `findAll()`)
 * accept a logical or an already-prefixed table name: {@see WpTableNames} builds
 * the physical name. The table and every record or condition key are untrusted
 * (the framework's `RecordConnectionInterface` says so) and are written into
 * SQL text, so each must be a bare identifier (`[A-Za-z_][A-Za-z0-9_]*`):
 * anything else throws an {@see InvalidArgumentException} before `$wpdb` is
 * called, and is never escaped. A checked name is then quoted: by the
 * dialect's `quoteIdentifier()` in the SQL `find()` and `findAll()` write, by
 * `$wpdb` itself in `insert()`, `update()` and `delete()`. `delete()` with
 * empty conditions throws a {@see MiddagPersistenceException}. Raw SQL passed
 * to `execute()`, `fetch()` and `fetchAll()` is sent as written.
 *
 * Public surface: the consumer's composition root registers it for the framework
 * {@see ConnectionAdapterInterface} and references it when wiring the
 * `$wpdb`-backed services above it.
 *
 * @api
 */
final readonly class WpdbConnectionAdapter implements ConnectionAdapterInterface
{
    private SqlDialectInterface $dialect;

    /**
     * Nesting depth of the open transaction, shared by every call on this adapter.
     */
    private stdClass $transactionState;

    public function __construct(
        private wpdb $wpdb,
        private WpTableNames $tables,
        ?SqlDialectInterface $dialect = null,
    ) {
        $this->dialect = $dialect ?? new WpdbSqlDialect($tables);
        $this->transactionState = new stdClass();
        $this->transactionState->depth = 0;
    }

    public function supports(Capability $feature): bool
    {
        return match ($feature) {
            // $wpdb has START TRANSACTION / COMMIT / ROLLBACK; only meaningful on
            // InnoDB. We report true and leave engine choice to the schema layer.
            Capability::Transactions => true,
            // MySQL 8.0+ and MariaDB 10.11+ ship the JSON functions.
            Capability::JsonWhere => true,
            // INSERT ... ON DUPLICATE KEY UPDATE.
            Capability::Upsert => true,
            // InnoDB locks rows on MySQL and MariaDB (SELECT ... FOR UPDATE).
            Capability::RowLock => true,
            // Not supported: Streaming (no native unbuffered cursor; fetchAll
            // buffers the whole result set), Returning (MySQL has no
            // RETURNING) and SchemaDiff (WordPress owns its schema lifecycle
            // via dbDelta()). The enum is open: a capability this adapter does
            // not list is not supported either.
            default => false,
        };
    }

    public function dialect(): SqlDialectInterface
    {
        return $this->dialect;
    }

    public function execute(string $sql, array $params = []): int
    {
        $result = $this->wpdb->query($this->prepare($sql, $params));

        if ($result === false) {
            throw new WordPressDatabaseException(sprintf('wpdb query failed: %s', $this->wpdb->last_error));
        }

        return (int) $result;
    }

    public function fetch(string $sql, array $params = []): ?array
    {
        /** @var null|array<string, mixed> $row */
        $row = $this->wpdb->get_row($this->prepare($sql, $params), ARRAY_A);
        $this->assertNoError();

        return $row ?? null;
    }

    public function fetchAll(string $sql, array $params = []): array
    {
        /** @var array<int, array<string, mixed>> $rows */
        $rows = $this->wpdb->get_results($this->prepare($sql, $params), ARRAY_A);
        $this->assertNoError();

        return $rows ?: [];
    }

    public function transaction(callable $work): mixed
    {
        // The outermost call owns the real transaction; a nested call runs in a
        // SAVEPOINT, so its failure rolls back only its own work.
        $depth = $this->transactionState->depth;
        $savepoint = 'wp_adapter_sp_' . $depth;

        $this->wpdb->query($depth === 0 ? 'START TRANSACTION' : 'SAVEPOINT ' . $savepoint);
        ++$this->transactionState->depth;

        try {
            $result = $work($this);
            --$this->transactionState->depth;
            $this->wpdb->query($depth === 0 ? 'COMMIT' : 'RELEASE SAVEPOINT ' . $savepoint);

            return $result;
        } catch (Throwable $throwable) {
            $this->transactionState->depth = $depth;
            $this->wpdb->query($depth === 0 ? 'ROLLBACK' : 'ROLLBACK TO SAVEPOINT ' . $savepoint);

            throw $throwable;
        }
    }

    public function insert(string $table, array $record): int
    {
        $physical = $this->physicalTable($table);
        $this->assertColumns($record);

        $result = $this->wpdb->insert($physical, $record);

        if ($result === false) {
            throw new WordPressDatabaseException(sprintf('wpdb insert into [%s] failed: %s', $table, $this->wpdb->last_error));
        }

        return $this->wpdb->insert_id;
    }

    public function update(string $table, array $record): void
    {
        $physical = $this->physicalTable($table);
        $this->assertColumns($record);

        if (!isset($record['id'])) {
            throw new WordPressDatabaseException(sprintf('update() into [%s] requires an "id" element.', $table));
        }

        $id = $record['id'];
        unset($record['id']);

        $result = $this->wpdb->update($physical, $record, ['id' => $id]);

        if ($result === false) {
            throw new WordPressDatabaseException(sprintf('wpdb update of [%s] failed: %s', $table, $this->wpdb->last_error));
        }
    }

    public function delete(string $table, array $conditions): void
    {
        $physical = $this->physicalTable($table);
        $this->assertColumns($conditions);

        if ($conditions === []) {
            // Empty conditions would delete every row; an intentional bulk delete
            // goes through the query builder.
            throw new MiddagPersistenceException(sprintf('wpdb delete from [%s] refused: empty conditions would delete every row.', $table));
        }

        $result = $this->wpdb->delete($physical, $conditions);

        if ($result === false) {
            throw new WordPressDatabaseException(sprintf('wpdb delete from [%s] failed: %s', $table, $this->wpdb->last_error));
        }
    }

    public function find(string $table, array $conditions): ?array
    {
        $physical = $this->physicalTable($table);
        $this->assertColumns($conditions);
        [$where, $params] = $this->compileConditions($conditions);
        $sql = sprintf('SELECT * FROM %s%s LIMIT 1', $this->dialect->quoteIdentifier($physical), $where);

        return $this->fetch($sql, $params);
    }

    public function findAll(string $table, array $conditions = []): array
    {
        $physical = $this->physicalTable($table);
        $this->assertColumns($conditions);
        [$where, $params] = $this->compileConditions($conditions);
        $sql = sprintf('SELECT * FROM %s%s', $this->dialect->quoteIdentifier($physical), $where);

        return $this->fetchAll($sql, $params);
    }

    public function cursor(string $sql, array $params = []): iterable
    {
        // $wpdb has no unbuffered cursor; buffer and yield to satisfy the
        // recordset semantics of the contract. STREAMING capability is false.
        foreach ($this->fetchAll($sql, $params) as $row) {
            yield $row;
        }
    }

    /**
     * Render a $wpdb->prepare()-safe SQL string from positional or named params.
     *
     * The SQL is walked once, left to right. A named placeholder (`:name`) is
     * matched as a whole name (`:id` never matches `:idx`), may repeat, and its
     * value is appended in the order the placeholders appear. Quoted strings,
     * backtick identifiers and comments are opaque runs: no placeholder inside
     * them is replaced. Comments follow the MySQL and MariaDB lexer: `#` and
     * `-- ` (two dashes then whitespace, a control character or the end) run to
     * the end of the line, `/* ... *\/` runs to the first `*\/` or, unterminated,
     * to the end. An executable comment (`/*!`, `/*M!`) is read as SQL by the
     * server, so it is refused when params are given. Positional `?`
     * placeholders take the list in order. Params with no placeholder are
     * ignored; a named placeholder with no param is an error.
     *
     * `$wpdb->prepare()` reads every `%` of the string it gets as the start of
     * a placeholder, inside quotes too. So every `%` that is not one of the
     * placeholders this method writes, in a quoted identifier, a string literal
     * or bare SQL, is passed doubled: `$wpdb->prepare()` turns `%%` back into
     * `%`, and an identifier such as `` `a%1$s` `` reaches the database as
     * written instead of becoming a second, unquoted copy of a parameter. With
     * no params `$wpdb->prepare()` is not called and the SQL is returned as
     * given, so the database sees the same text either way.
     *
     * `$wpdb->prepare()` also strips the quotes around `'%s'` and `"%s"`
     * before it quotes the value itself. A placeholder written right between
     * two literals (`'a'?'b'`) would read as `'%s'` there and its value would
     * reach the database as bare SQL, so a placeholder is never written next
     * to a quote: see {@see apartFromQuotes()}.
     *
     * @param array<int|string, mixed> $params
     */
    private function prepare(string $sql, array $params): string
    {
        if ($params === []) {
            return $sql;
        }

        $named = [];
        foreach ($params as $name => $value) {
            $named[ltrim((string) $name, ':')] = $value;
        }

        $isNamed = $this->isAssoc($params);
        $positional = array_values($params);
        $ordered = [];
        $position = 0;
        $out = '';
        $length = strlen($sql);

        for ($i = 0; $i < $length; ++$i) {
            $char = $sql[$i];
            $end = in_array($char, ["'", '"', '`'], true) ? $this->quotedEnd($sql, $i, $length) : $this->commentEnd($sql, $i, $length);

            if ($end !== null) {
                $out .= str_replace('%', '%%', substr($sql, $i, $end - $i));
                $i = $end - 1;

                continue;
            }

            if ($isNamed && $char === ':' && preg_match('/\G:([A-Za-z_][A-Za-z0-9_]*)/', $sql, $match, 0, $i) === 1) {
                if (!array_key_exists($match[1], $named)) {
                    throw new WordPressDatabaseException(sprintf('No value was given for the named parameter ":%s".', $match[1]));
                }

                $out .= $this->apartFromQuotes($this->placeholderFor($named[$match[1]]), $out, $sql[$i + strlen($match[0])] ?? '');
                $ordered[] = $named[$match[1]];
                $i += strlen($match[0]) - 1;

                continue;
            }

            if (!$isNamed && $char === '?' && array_key_exists($position, $positional)) {
                $out .= $this->apartFromQuotes($this->placeholderFor($positional[$position]), $out, $sql[$i + 1] ?? '');
                $ordered[] = $positional[$position++];

                continue;
            }

            $out .= $char === '%' ? '%%' : $char;
        }

        return $this->wpdb->prepare($out, ...$ordered);
    }

    /**
     * Offset just past the comment that opens at `$start`, or null when no
     * comment opens there. Mirrors the MySQL and MariaDB lexer, so text the
     * server reads as SQL is never taken for a comment and a comment never
     * hides a placeholder the server would read.
     *
     * @throws WordPressDatabaseException on an executable comment (`/*!`, `/*M!`)
     */
    private function commentEnd(string $sql, int $start, int $length): ?int
    {
        $char = $sql[$start];
        $next = $sql[$start + 1] ?? '';

        if ($char === '#' || ($char === '-' && $next === '-' && $this->endsDoubleDash($sql[$start + 2] ?? ''))) {
            $newline = strpos($sql, "\n", $start);

            return $newline === false ? $length : $newline;
        }

        if ($char !== '/' || $next !== '*') {
            return null;
        }

        if (preg_match('/\G\/\*M?!/i', $sql, $match, 0, $start) === 1) {
            throw new WordPressDatabaseException('An executable comment (/*! or /*M!) is refused in SQL with parameters: the server reads its text as SQL.');
        }

        $close = strpos($sql, '*/', $start + 2);

        return $close === false ? $length : $close + 2;
    }

    /**
     * `--` opens a comment only when whitespace, a control character or the end of the SQL follows it.
     */
    private function endsDoubleDash(string $char): bool
    {
        return $char === '' || ord($char) <= 0x20 || ord($char) === 0x7F;
    }

    /**
     * Offset just past the quoted run that opens at `$start` (handles doubled and backslash-escaped quotes).
     */
    private function quotedEnd(string $sql, int $start, int $length): int
    {
        $quote = $sql[$start];

        for ($i = $start + 1; $i < $length; ++$i) {
            if ($sql[$i] === '\\' && $quote !== '`') {
                ++$i;

                continue;
            }

            if ($sql[$i] === $quote) {
                if (($sql[$i + 1] ?? '') === $quote) {
                    ++$i;

                    continue;
                }

                return $i + 1;
            }
        }

        return $length;
    }

    /**
     * Physical name of a table. The logical name is checked by
     * {@see WpTableNames::physical()} first, so a dialect that was injected
     * cannot let an unchecked name reach `$wpdb`.
     *
     * @throws InvalidArgumentException when the name is not a bare identifier
     */
    private function physicalTable(string $table): string
    {
        $this->tables->physical($table);

        return $this->dialect->table($table);
    }

    /**
     * Refuse a record or condition key that is not a bare column name.
     *
     * @param array<int|string, mixed> $columns
     *
     * @throws InvalidArgumentException
     */
    private function assertColumns(array $columns): void
    {
        foreach (array_keys($columns) as $column) {
            if (!WpSqlIdentifier::isValid((string) $column)) {
                throw new InvalidArgumentException(sprintf('Column name "%s" must match [A-Za-z_][A-Za-z0-9_]{0,63}.', WpSqlIdentifier::excerpt((string) $column)));
            }
        }
    }

    private function assertNoError(): void
    {
        if ($this->wpdb->last_error !== '') {
            throw new WordPressDatabaseException(sprintf('wpdb query failed: %s', $this->wpdb->last_error));
        }
    }

    /**
     * Put a space between a placeholder and a `'` or `"` on either side of it.
     *
     * Without it `'a'?'b'` reaches `$wpdb->prepare()` as `'a'%s'b'`, whose
     * `'%s'` it unquotes, and the value is no longer a literal. MySQL and
     * MariaDB concatenate adjacent string literals, so `'a' 'v' 'b'` is the
     * one string the SQL as written asks for.
     */
    private function apartFromQuotes(string $placeholder, string $before, string $after): string
    {
        $quotes = ["'", '"'];

        return (in_array(substr($before, -1), $quotes, true) ? ' ' : '')
            . $placeholder
            . (in_array($after, $quotes, true) ? ' ' : '');
    }

    private function placeholderFor(mixed $value): string
    {
        return match (true) {
            is_int($value), is_bool($value) => '%d',
            is_float($value) => '%f',
            default => '%s',
        };
    }

    /**
     * Compile an equality WHERE clause from a column => value map. Each
     * column was checked by {@see assertColumns()} and is quoted through the
     * dialect, so a reserved word such as `order` is a column too.
     *
     * @param array<string, mixed> $conditions
     *
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function compileConditions(array $conditions): array
    {
        if ($conditions === []) {
            return ['', []];
        }

        $fragments = [];
        $params = [];
        $i = 0;
        foreach ($conditions as $column => $value) {
            $param = 'w' . $i++;
            $fragments[] = sprintf('%s = :%s', $this->dialect->quoteIdentifier($column), $param);
            $params[$param] = $value;
        }

        return [' WHERE ' . implode(' AND ', $fragments), $params];
    }

    /**
     * @param array<int|string, mixed> $array
     */
    private function isAssoc(array $array): bool
    {
        return array_keys($array) !== range(0, count($array) - 1);
    }
}
