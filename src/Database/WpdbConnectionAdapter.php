<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Database;

use Closure;
use Error;
use InvalidArgumentException;
use Middag\Framework\Database\AfterCommitQueue;
use Middag\Framework\Database\Contract\ConnectionAdapterInterface;
use Middag\Framework\Database\Contract\SqlDialectInterface;
use Middag\Framework\Database\Enum\Capability;
use Middag\Framework\Exception\MiddagDuplicateRecordException;
use Middag\Framework\Exception\MiddagPersistenceException;
use Middag\WordPress\Exception\WordPressDatabaseException;
use Middag\WordPress\Exception\WpOuterTransactionEndedException;
use Middag\WordPress\Logging\LoggerWithoutContainer;
use mysqli;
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
 * take a logical table name only: {@see WpTableNames} builds the physical name,
 * and a name that already carries the prefix is prefixed again. The table and every record or condition key are untrusted
 * (the framework's `RecordConnectionInterface` says so) and are written into
 * SQL text, so each must be a bare identifier (`[A-Za-z_][A-Za-z0-9_]*`):
 * anything else throws an {@see InvalidArgumentException} before `$wpdb` is
 * called, and is never escaped. A checked name is then quoted: by the
 * dialect's `quoteIdentifier()` in the SQL `find()` and `findAll()` write, by
 * `$wpdb` itself in `insert()`, `update()` and `delete()`. `delete()` with
 * empty conditions throws a {@see MiddagPersistenceException}. Raw SQL passed
 * to `execute()`, `fetch()` and `fetchAll()` is sent as written, with each
 * `?` or `:name` placeholder replaced by an escaped SQL literal the adapter
 * builds itself: `$wpdb->prepare()` is never called on it.
 *
 * Public surface: the consumer's composition root registers it for the framework
 * {@see ConnectionAdapterInterface} and references it when wiring the
 * `$wpdb`-backed services above it.
 *
 * @api
 */
final readonly class WpdbConnectionAdapter implements ConnectionAdapterInterface
{
    /**
     * The version of the shape of the transaction state (see
     * {@see sharedState()}). A change of the shape raises it, and the shape does
     * not change in the 2.x.
     *
     * @internal
     */
    public const int STATE_VERSION = 2;

    /**
     * Connection charsets whose every byte above 0x7F belongs to a character
     * with no ASCII byte in it: the UTF-8 names, the EUC charsets whose trail
     * bytes are all above 0x7F (`ujis`, `eucjpms`, `gb2312`) and the
     * single-byte charsets of MySQL and MariaDB. `euckr` is left out: MySQL
     * reads it with the CP949 extension, whose trail bytes include ASCII
     * letters.
     *
     * @var list<string>
     */
    private const array SAFE_CHARSETS = [
        'utf8mb4', 'utf8mb3', 'utf8',
        'ujis', 'eucjpms', 'gb2312',
        'ascii', 'binary', 'armscii8', 'cp850', 'cp852', 'cp866',
        'cp1250', 'cp1251', 'cp1256', 'cp1257', 'dec8', 'geostd8', 'greek',
        'hebrew', 'hp8', 'keybcs2', 'koi8r', 'koi8u', 'latin1', 'latin2',
        'latin5', 'latin7', 'macce', 'macroman', 'swe7', 'tis620',
    ];

    /**
     * What the server may read between two words of a statement in the SQL
     * as {@see bind()} walked it: whitespace, the markers of an executable
     * comment (whose text the server reads), or a comment, left only in the
     * text after a quoted run with a backslash. A byte above 0x7F counts as
     * whitespace, and after `--` as the space that opens a comment: a
     * single-byte charset such as latin1 reads 0xA0 so, and `--` is not
     * blanked by the walker then when no params are given. The refusal
     * checks built on it refuse on any match, so a wider gap only refuses
     * more there. {@see isDdl()} picks a count with it, so it reads each
     * piece of a gap whole: a comment the walker kept is never cut short to
     * read a word inside it as a keyword.
     */
    private const string GAP = '(?:[\s\x80-\xFF]|/\*M?!\d*|\*/|/\*.*?(?:\*/|\z)|#[^\n]*|--(?=[\x00-\x20\x7F-\xFF]|\z)[^\n]*)';

    private SqlDialectInterface $dialect;

    /**
     * The state of the transaction of the connection, shared by every adapter
     * over the same `$wpdb` (see {@see sharedState()}). Null when the property
     * holds a state of another version, which this copy never writes: then
     * {@see SeenTransactionState} reads what can be read.
     */
    private ?stdClass $transactionState;

    /** The list of the works that run now, of this adapter alone, when the state is of another version. */
    private stdClass $alone;

    private WpdbStrictWrite $strict;

    private string $component;

    /**
     * @param null|string $component the name of the plugin, which the message of another plugin says; its table prefix when null
     */
    public function __construct(
        private wpdb $wpdb,
        private WpTableNames $tables,
        ?SqlDialectInterface $dialect = null,
        ?string $component = null,
    ) {
        $this->dialect = $dialect ?? new WpdbSqlDialect($tables);
        $this->component = $component ?? rtrim($tables->pluginPrefix(), '_');
        $this->transactionState = $this->sharedState($wpdb);
        $this->alone = new stdClass();
        $this->alone->running = null;
        $this->listen();
        $this->strict = new WpdbStrictWrite($wpdb);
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
            // MySQL and MariaDB take UPDATE ... LIMIT n: the query builder's
            // update() appends the dialect's limit clause when it is claimed.
            Capability::UpdateLimit => true,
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

    /**
     * Returns the number of rows the statement affected, as the driver
     * reports it: 0 when no row matched or changed, and 0 for DDL.
     *
     * `$wpdb->query()` returns `true` for `CREATE`, `ALTER`, `TRUNCATE` and
     * `DROP`, the affected rows only for a statement that starts with
     * `INSERT`, `REPLACE`, `UPDATE` or `DELETE`, and the number of rows read
     * for anything else, a statement that starts with a comment included.
     * `true` is 0, whatever the server counted: a copying `ALTER TABLE` and
     * `CREATE TABLE ... SELECT` report the rows they copied, and the contract
     * names 0 for DDL. wpdb tells DDL by a keyword at the start followed by
     * whitespace, so a DDL statement that starts with a comment
     * (`/* m *\/ CREATE TABLE x SELECT ...`) or has a comment right after
     * its keyword (`ALTER/**\/TABLE`) comes back as a number: the first
     * keyword of the SQL as {@see bind()} walked it, after anything in
     * {@see GAP}, decides then, and `CREATE`, `ALTER`, `TRUNCATE`, `DROP`
     * and `RENAME` are 0 too (see {@see isDdl()}). Any other count is read
     * from the mysqli connection itself (`mysqli_affected_rows()`, which
     * wpdb reads for its own DML branch) when `$wpdb` holds an open one, and
     * is the value `query()` returned when it does not.
     * A drop-in that answers `query()` without running the statement on
     * that connection (a query cache, or a router that ran it on another
     * handle) leaves the previous statement's count there; so does a
     * `log_query_custom_data` callback that runs a query when `SAVEQUERIES`
     * is on, as it does for wpdb's own count; see WP-012.
     *
     * MySQL and MariaDB report changed rows, not matched rows: an `UPDATE`
     * that writes the values a row already holds affects 0 rows. A site that
     * opens the connection with `MYSQLI_CLIENT_FOUND_ROWS` in the
     * `MYSQL_CLIENT_FLAGS` constant gets matched rows instead; a guarded
     * claim (`UPDATE ... WHERE ... IS NULL`) is unaffected, because the
     * guard leaves the claimed row unmatched. The count of an upsert is the
     * driver's too: `INSERT ... ON DUPLICATE KEY UPDATE` counts 1 for each
     * inserted row, 2 for each updated row and 0 for a row left unchanged,
     * and `REPLACE` counts 1 for each new row plus 1 for each row it
     * deleted to make room.
     *
     * `OPTIMIZE`, `ANALYZE`, `REPAIR` and `CHECK TABLE` are not DDL: they
     * answer with a status result set, which wpdb reads as rows, and are run
     * with {@see fetchAll()} to read it, outside a transaction boundary.
     * Through `execute()` they return what the driver reports for that
     * result set, as the framework's PDO adapter does on MySQL.
     *
     * Inside a {@see transaction()} call, DDL and every statement that ends
     * the open transaction or may end it (see {@see endsTransaction()}:
     * transaction control, the statements the server commits the open
     * transaction before, such as `LOCK TABLES`, `OPTIMIZE`, `CHECK TABLE`
     * or `GRANT`, and a compound statement, `CALL` or `EXECUTE`, whose body
     * is not read) are refused before they are sent, and so is a
     * `SAVEPOINT` with a name the adapter reserves (see
     * {@see setsAdapterSavepoint()}). Only `execute()` is
     * guarded: {@see fetch()} and {@see fetchAll()} are reads and send what
     * they are given, so a statement that ends the transaction sent through
     * them is caught only by the savepoint the outermost boundary holds
     * (see {@see transaction()}).
     *
     * An `INSERT`, `REPLACE` or `UPDATE` runs in the strict mode of the server,
     * as `insert()` and `update()` do: a required column that is left out, and
     * a value that the column does not hold, are refused and nothing is saved
     * (see {@see WpdbStrictWrite}).
     */
    public function execute(string $sql, array $params = []): int
    {
        $final = $this->finalSql($sql, $params, $statements, $words);

        // A server may skip a version-gated executable comment, so the first
        // keyword is read with its text and without it.
        $skipped = $this->withoutGatedComments($statements);
        $open = $this->transactionDepth() > 0;

        if (!$open && $this->savesWhatIsOpen($statements, $skipped)) {
            DdlGuard::look($this->wpdb, $this->tables->pluginPrefix(), 'The change of the tables');
        }

        if ($open && ($this->isDdl($statements) || $this->isDdl($skipped))) {
            throw new WordPressDatabaseException('DDL (CREATE, ALTER, DROP, TRUNCATE, RENAME) is refused inside a transaction boundary: the server commits the open transaction implicitly before it. Run it outside the boundary.');
        }

        if ($open && ($this->endsTransaction($statements, $words) || $this->endsTransaction($skipped, $this->withoutGatedComments($words)))) {
            throw new WordPressDatabaseException('A statement that ends the open transaction, or may end it, is refused inside a transaction boundary: transaction control, one the server commits the open transaction before (such as LOCK TABLES, OPTIMIZE, CHECK TABLE or GRANT), or a compound statement, CALL or EXECUTE, whose body the adapter does not read. Run it outside the boundary.');
        }

        if ($open && ($this->setsAdapterSavepoint($words) || $this->setsAdapterSavepoint($this->withoutGatedComments($words)))) {
            throw new WordPressDatabaseException("A SAVEPOINT named like the adapter's own (wp_adapter_sp_<n>) is refused inside a transaction boundary: the name is reserved by the adapter, and reusing it would replace the savepoint a failed boundary rolls back to. Use another name.");
        }

        $this->beforeWrite();
        $result = $this->strict->run(fn (): bool|int => $this->wpdb->query($final), $this->mysqli());
        // Read before the session check, which may send a query of its own.
        $failure = $result === false ? $this->failure('wpdb query failed.') : null;
        $this->afterWrite();

        if ($failure instanceof MiddagPersistenceException) {
            throw $failure;
        }

        if ($result === true || $this->isDdl($statements)) {
            return 0;
        }

        $connection = $this->mysqli();

        if ($connection instanceof mysqli) {
            try {
                $affected = mysqli_affected_rows($connection);
            } catch (Error) {
                // A connection that is not open (never connected, or closed).
                $affected = -1;
            }

            if (\is_int($affected) && $affected >= 0) {
                return $affected;
            }
        }

        return $result;
    }

    public function fetch(string $sql, array $params = []): ?array
    {
        /** @var null|array<string, mixed> $row */
        $row = $this->wpdb->get_row($this->finalSql($sql, $params), ARRAY_A);
        $this->assertNoError();

        return $row ?? null;
    }

    public function fetchAll(string $sql, array $params = []): array
    {
        /** @var array<int, array<string, mixed>> $rows */
        $rows = $this->wpdb->get_results($this->finalSql($sql, $params), ARRAY_A);
        $this->assertNoError();

        return $rows ?: [];
    }

    /**
     * How many {@see transaction()} calls are open on the connection, by this
     * adapter or by any other over the same `$wpdb`: 0 outside one, 1 inside
     * the outermost, more inside a nested one. Beside a copy of this package
     * that keeps the state in another format, it is the count of that copy, and
     * 1 when that count cannot be read: something may be open.
     */
    public function transactionDepth(): int
    {
        return $this->transactionState->depth ?? SeenTransactionState::on($this->wpdb)->depth ?? 1;
    }

    /**
     * Keeps a work for after the outermost commit, or runs it now when no
     * transaction is open.
     *
     * The work gets `true` after the commit, and `false` when the transaction
     * ended with no answer from the server that it was committed; it is not
     * called at all when the part of the transaction that registered it was
     * rolled back. It must not throw.
     *
     * The answer is `false`, and the work never runs, when the end of the
     * transaction cannot be seen from here: a copy of this package that keeps
     * the state in another format opened it, somebody opened it past the
     * library, or the server already ended it.
     *
     * @internal called by {@see WpTransactionManager::afterCommit()}
     *
     * @param Closure(bool): void $work
     */
    public function afterCommit(Closure $work): bool
    {
        if ($this->transactionDepth() === 0) {
            if ($this->isInsideAnother()) {
                return false;
            }

            $this->settle([$work], true);

            return true;
        }

        $state = $this->transactionState;

        if (!$state instanceof stdClass || $state->ended || $state->joined) {
            return false;
        }

        $state->works[] = $work;

        return true;
    }

    /**
     * Runs the work in a transaction, or in a savepoint when one is open: a
     * failure rolls back its own work and is rethrown. The first failure of a
     * plugin, a nested call or a statement that the database refused, ends
     * every boundary of that plugin: nothing of it is saved, also when the work
     * catches it. The boundary of another plugin goes on. A write to a table whose engine has no
     * transactions (MyISAM, on old installs) is not undone by the rollback.
     * The transaction belongs to the connection: a call on another adapter
     * over the same `$wpdb`, such as another plugin's, nests in it.
     *
     * A deadlock, a DDL statement, a lock wait timeout when
     * `innodb_rollback_on_timeout` is ON (with InnoDB's default, OFF, the
     * timeout rolls back only its statement), or a session the server
     * dropped and wpdb replaced ends the whole transaction on the server:
     * the savepoint is then gone, so its rollback or release throws a
     * {@see WordPressDatabaseException}, no nested call opens, and the
     * outermost call rolls back and throws instead of committing. A deadlock
     * or such a timeout that the work catches, from a statement this adapter
     * sent, is recorded too. A savepoint statement, the `COMMIT` or the
     * rollback of a failed call that fails, or that runs on another session
     * than the one that started the transaction (a reconnect, or a
     * read/write-splitting drop-in that read from a replica), rolls back the
     * whole transaction with a plain `ROLLBACK` before it throws, in a
     * nested call too: no failed call leaves the transaction open on the
     * session that holds it. `execute()` refuses DDL and every statement
     * that ends the open transaction or may end it inside a call (see
     * {@see endsTransaction()}), and every write
     * (`execute()`, `insert()`, `update()`, `delete()`) is refused once the
     * transaction is known to be ended, since it would run in autocommit.
     *
     * Inside a transaction that other code opened straight through `$wpdb`, the
     * outermost call is a savepoint too: it sends no `START TRANSACTION`, no
     * `COMMIT` and no plain `ROLLBACK`, and that code saves or undoes the work
     * with its own. When that transaction ended before the work, a
     * {@see WpOuterTransactionEndedException} is thrown.
     *
     * The outermost call holds a savepoint of its own (`wp_adapter_sp_0` and a random part)
     * and releases it before the `COMMIT`. A transaction the server ended
     * through a statement sent straight through `$wpdb`, whose error wpdb
     * swallows (a deadlock, a lock wait timeout that rolls back, DDL or any
     * other implicit commit, a `COMMIT` or `ROLLBACK`), has lost that
     * savepoint too: its release fails, and the outermost call rolls back
     * and throws instead of committing, with or without a nested call. Such
     * a statement is seen only there, not when it runs: the work before it
     * and the adapter's writes after it may then be committed, as the
     * exception says.
     */
    public function transaction(callable $work): mixed
    {
        try {
            return $this->boundary($work);
        } finally {
            if ($this->transactionState instanceof stdClass && $this->transactionState->depth === 0) {
                $this->transactionState->joined = false;
            }
        }
    }

    public function insert(string $table, array $record): int
    {
        $physical = $this->physicalTable($table);
        $this->assertColumns($record);
        $values = self::withNumbersForBools($record);

        $this->beforeWrite();
        $result = $this->strict->run(fn (): bool|int => $this->wpdb->insert($physical, $values), $this->mysqli());
        $failure = $result === false ? $this->failure(sprintf('wpdb insert into [%s] failed.', $table)) : null;
        $this->afterWrite();

        if ($failure instanceof MiddagPersistenceException) {
            throw $failure;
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
        $values = self::withNumbersForBools($record);

        $this->beforeWrite();
        $result = $this->strict->run(fn (): bool|int => $this->wpdb->update($physical, $values, ['id' => $id]), $this->mysqli());
        $failure = $result === false ? $this->failure(sprintf('wpdb update of [%s] failed.', $table)) : null;
        $this->afterWrite();

        if ($failure instanceof MiddagPersistenceException) {
            throw $failure;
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

        $this->beforeWrite();
        $result = $this->wpdb->delete($physical, $conditions);
        $failure = $result === false ? $this->failure(sprintf('wpdb delete from [%s] failed.', $table)) : null;
        $this->afterWrite();

        if ($failure instanceof MiddagPersistenceException) {
            throw $failure;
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
     * `$wpdb` writes `false` as an empty text, which a column of numbers refuses in
     * the strict mode. It goes as `0`, as in {@see execute()}.
     *
     * @param array<string, mixed> $record
     *
     * @return array<string, mixed>
     */
    private static function withNumbersForBools(array $record): array
    {
        return array_map(static fn (mixed $value): mixed => is_bool($value) ? (int) $value : $value, $record);
    }

    /**
     * The SQL to send: the params inlined by {@see bind()}, then wpdb's
     * placeholder-escape string swapped back to `%` right here.
     *
     * `$wpdb->_real_escape()` hides every `%` of a value behind that string
     * and wpdb's `query` filter restores it, but a filter can be removed: the
     * swap is done once more on the final SQL so the value never depends on
     * it. Doing it twice is a no-op, because the string holds no `%`.
     *
     * @param array<int|string, mixed> $params
     *
     * @param-out string                 $statements the SQL as {@see bind()} walked it
     * @param-out string                 $words      the same, with a one-word quoted identifier kept (see {@see bind()})
     *
     * @throws WordPressDatabaseException
     */
    private function finalSql(string $sql, array $params, ?string &$statements = null, ?string &$words = null): string
    {
        return $this->wpdb->remove_placeholder_escape($this->bind($sql, $params, $statements, $words));
    }

    /**
     * Whether the statement is DDL by its first keyword: `CREATE`, `ALTER`,
     * `TRUNCATE`, `DROP` or `RENAME`, in any case, after anything in
     * {@see GAP} (whitespace, a byte above 0x7F, a comment, the marker of an
     * executable comment, whose text the server reads as SQL) and followed
     * by anything but a word character, a comment included.
     *
     * Each piece of the gap is read whole (an atomic group): a `#` or `--`
     * comment the walker kept, which it does for `--` followed by a byte
     * above 0x7F when no params are given, runs to its newline, so a word
     * inside it is never the keyword.
     *
     * The marker of an executable comment counts whatever its version: a
     * server older than the version in `/*!NNNNN`, or MySQL for `/*M!`,
     * skips that comment, so `/*!99999 DROP TABLE t *\/ UPDATE t SET a = 1`
     * runs the `UPDATE` and returns 0. Accepted: the server version is not
     * known here, and such SQL is written by its author. Inside a boundary
     * {@see execute()} reads the statement a second time without each
     * version-gated comment (see {@see withoutGatedComments()}), so
     * `/*!99999 SELECT 1 *\/ DROP TABLE t` is refused too.
     *
     * `CREATE TEMPORARY TABLE` and `DROP TEMPORARY TABLE` read as DDL too,
     * although they do not commit the open transaction: inside a boundary
     * they are refused, an over-refusal that fails closed.
     *
     * `$statements` is the SQL as {@see bind()} walked it, so a comment is
     * already one space and a quoted run never reads as a keyword.
     */
    private function isDdl(string $statements): bool
    {
        return preg_match('~\A(?>' . self::GAP . ')*(?:CREATE|ALTER|TRUNCATE|DROP|RENAME)(?![\w$])~is', $statements) === 1;
    }

    /**
     * Whether the statement ends the open transaction, or may end it, and
     * is not DDL, by its first keyword as {@see isDdl()} reads it:
     *
     * - transaction control: `COMMIT`, `ROLLBACK` (`ROLLBACK TO` a savepoint
     *   too), `BEGIN` (MariaDB's `BEGIN NOT ATOMIC` block too), `START`
     *   (`START TRANSACTION`, and `START REPLICA` or `SLAVE`), `RELEASE`,
     *   `XA`, and a `SET` that names `autocommit`, in any scope and quoted
     *   or not (`` `autocommit` ``, `@@session.autocommit`, and
     *   `"autocommit"` under `ANSI_QUOTES`, read from `$words`);
     * - the statements MySQL 8.4 and MariaDB 11.4 commit the open
     *   transaction before: `LOCK`, `UNLOCK`, `OPTIMIZE`, `ANALYZE`,
     *   `REPAIR`, `CHECK`, `FLUSH`, `GRANT`, `REVOKE`, `RESET`, `INSTALL`,
     *   `UNINSTALL`, `IMPORT`, `LOAD INDEX`, `CACHE INDEX`, `SET PASSWORD`,
     *   `STOP` (`STOP REPLICA` or `SLAVE`), `CHANGE` (`CHANGE REPLICATION
     *   SOURCE TO`, `CHANGE MASTER TO`), MariaDB's `BACKUP` (`BACKUP STAGE`)
     *   and `SHUTDOWN`; DDL is {@see isDdl()}'s;
     * - a statement whose body the adapter does not read, which may hold
     *   any of these: a compound statement outside a routine (MariaDB's
     *   `IF`, `CASE`, `WHILE`, `LOOP`, `REPEAT` and `FOR` blocks, and a block
     *   that opens with a label, `lbl:`), `CALL`, and `EXECUTE` (MariaDB's
     *   `EXECUTE IMMEDIATE` too), and under MariaDB's `sql_mode=ORACLE` a
     *   block that opens with `DECLARE` or a `<<label>>`. `PREPARE` runs
     *   nothing, so it passes; the `EXECUTE` of what it prepared is refused.
     *
     * {@see execute()} asks it twice, for the SQL as written and without
     * each version-gated executable comment, which a server may skip:
     * `/*!99999 SELECT 1 *\/ COMMIT` runs the `COMMIT` on MySQL 8.4 and
     * MariaDB 11.4, and is refused.
     *
     * A `GRANT` or `FLUSH` the server then refuses for lack of privilege has
     * committed already. `ROLLBACK TO` and `RELEASE` a savepoint are refused
     * too: the adapter's own savepoints are on the same connection. The
     * check reads the first keyword only, so a column named like one of them
     * (`UPDATE t SET commit = 1`) passes. A double-quoted string that is one
     * word is read as a name, so `SET @a = "autocommit"` is refused too: a
     * known false positive that fails closed. Only the first statement is
     * read: a drop-in that runs several statements per query would run a
     * second one unread. A `SAVEPOINT` that reuses an adapter savepoint
     * name (`wp_adapter_sp_<n>`) is refused by {@see setsAdapterSavepoint()}.
     * A statement sent straight through `$wpdb`, past the adapter, is not
     * read at all; the savepoint
     * the outermost boundary holds makes it fail instead of committing (see
     * {@see transaction()}).
     */
    private function endsTransaction(string $statements, string $words): bool
    {
        $gap = '(?>' . self::GAP . ')';

        return preg_match('~\A' . $gap . '*(?:(?:COMMIT|ROLLBACK|BEGIN|START|RELEASE|XA|LOCK|UNLOCK|OPTIMIZE|ANALYZE|REPAIR|CHECK|FLUSH|GRANT|REVOKE|RESET|INSTALL|UNINSTALL|IMPORT|STOP|CHANGE|BACKUP|SHUTDOWN|CALL|EXECUTE|IF|CASE|WHILE|LOOP|REPEAT|FOR|DECLARE|(?:LOAD|CACHE)' . $gap . '+INDEX|SET' . $gap . '+PASSWORD)(?![\w$])|<<)~is', $statements) === 1
            // A label: a word (non-ASCII letters included), quoted or not,
            // then a colon, where a statement starts. A quoted label of more
            // than one word is blanked, which leaves the colon first.
            || preg_match('~\A' . $gap . '*(?:[\w$\x80-\xFF]+' . $gap . '*|([`"])[\w$\x80-\xFF]+\1' . $gap . '*)?:~is', $words) === 1
            || preg_match('~\A' . $gap . '*SET(?:(?=[`"])|(?![\w$]).*?(?:(?<![\w$@`"])|(?<=@@)))([`"]?)autocommit\1(?![\w$])~is', $words) === 1;
    }

    /**
     * Whether the statement sets a savepoint with a name the adapter
     * reserves (`wp_adapter_sp_<n>`), bare or quoted, in any case. The
     * server would replace the adapter's savepoint of that name, so the
     * rollback of a failed boundary would undo only the work after it.
     * Read from `$words`, where a quoted name of one word is kept.
     */
    private function setsAdapterSavepoint(string $words): bool
    {
        $gap = '(?>' . self::GAP . ')';

        return preg_match('~\A' . $gap . '*SAVEPOINT(?:' . $gap . '+|(?=[`"]))([`"]?)wp_adapter_sp_\d+(?:_[\w$]*)?\1(?![\w$])~is', $words) === 1;
    }

    /**
     * Whether the statement is a DDL before which the server saves the open
     * transaction. It does not for a temporary table.
     */
    private function savesWhatIsOpen(string $statements, string $skipped): bool
    {
        $gap = '(?>' . self::GAP . ')';

        return ($this->isDdl($statements) || $this->isDdl($skipped))
            && preg_match('~\A' . $gap . '*(?:CREATE|DROP)' . $gap . '+TEMPORARY' . $gap . '+TABLE(?![\w$])~is', $statements) !== 1;
    }

    /**
     * The SQL as {@see bind()} walked it, with each version-gated executable
     * comment (`/*!NNNNN ... *\/`, and MariaDB's `/*M! ... *\/`, which MySQL
     * skips whatever its version) as one space: the reading of a server that
     * skips it. `/*!` with no version is run by every server and stays.
     */
    private function withoutGatedComments(string $statements): string
    {
        return (string) preg_replace('~/\*(?:M!|!\d).*?(?:\*/|\z)~s', ' ', $statements);
    }

    /**
     * Inline the params into the SQL as ready SQL literals.
     *
     * The SQL is walked once, left to right. A named placeholder (`:name`) is
     * matched as a whole name (`:id` never matches `:idx`), may repeat, and
     * each occurrence takes the value of that name. Quoted strings, backtick
     * identifiers and comments are opaque runs: no placeholder inside them is
     * replaced. Comments follow the MySQL and MariaDB lexer: `#` and `-- `
     * (two dashes then whitespace, a control character or the end) run to the
     * end of the line, `/* ... *\/` runs to the first `*\/` or, unterminated,
     * to the end. An executable comment (`/*!`, `/*M!`) is read as SQL by the
     * server, so it is refused when params are given. Positional `?`
     * placeholders take the list in order. Params with no placeholder are
     * ignored; a named placeholder with no param is an error. A backslash
     * inside a `'` or `"` run of the SQL is refused when params are given
     * (see {@see quotedEnd()}). So is SQL whose reading depends on the
     * connection charset: a NUL byte, `--` followed by a byte above 0x7F, and
     * on a charset whose characters can end in an ASCII byte a byte above
     * 0x7F outside a `'` or `"` run (see {@see hasAsciiTrailBytes()}).
     *
     * Each placeholder is replaced by the literal {@see literal()} builds and
     * nothing else of the SQL is rewritten: a `%` in it reaches the database
     * as written. `$wpdb->prepare()` is never called, because it reads its own
     * printf format back out of the whole string, quotes included, and every
     * translation of `?` and `:name` into that format left a way for a value
     * to reach the database as bare SQL. A literal written next to a quote, a
     * word character or another literal gets a space on that side, so it never
     * merges with the token beside it (`'a'?'b'` becomes `'a' 'v' 'b'`, which
     * MySQL and MariaDB read as one concatenated string). Without params the
     * SQL is returned as given, after the `SET STATEMENT` check below.
     *
     * Every SQL, with or without params, is refused when it holds
     * `SET STATEMENT` outside its literals and comments (see
     * {@see assertNoSetStatement()}), or a `SET` statement that changes the
     * connection charset (see {@see assertNoCharsetChange()}).
     *
     * @param array<int|string, mixed> $params
     *
     * @param-out string                 $statements the SQL with each literal and comment as one space, as the checks read it
     * @param-out string                 $words      the same, with a backtick or double-quoted run that is one plain word kept as written
     *
     * @throws WordPressDatabaseException on `SET STATEMENT`, a charset change, a missing named param, an executable comment, a backslash in a quoted run, charset-dependent SQL or a value with no SQL literal
     */
    private function bind(string $sql, array $params, ?string &$statements = null, ?string &$words = null): string
    {
        $hasParams = $params !== [];

        if ($hasParams && str_contains($sql, "\0")) {
            throw new WordPressDatabaseException('A NUL byte in SQL with parameters is refused: the server may end a comment or the statement there, where the binding does not.');
        }

        $multibyte = $hasParams && $this->hasAsciiTrailBytes();
        $named = [];
        foreach ($params as $name => $value) {
            $named[ltrim((string) $name, ':')] = $value;
        }

        $isNamed = $this->isAssoc($params);
        $positional = array_values($params);
        $position = 0;
        $length = strlen($sql);

        // The whole SQL is walked before any literal is built, so a refused
        // run is reported before $wpdb is asked for anything. Each segment is
        // SQL text, or a bound value with the SQL character right after it.
        /** @var list<array{0: null, 1: mixed, 2: string}|array{0: string}> $segments */
        $segments = [];
        // The SQL as the server reads its statements: each opaque run is one
        // space. A quoted run with a backslash ends where the sql_mode says,
        // which the walker cannot know: from that run on, the rest of the SQL
        // stays in as written.
        $statements = '';
        // The same, with a backtick or double-quoted run that is one plain
        // word kept as written, because the server reads
        // `character_set_client` in backticks as the variable, and so
        // "character_set_client" under ANSI_QUOTES. Keeping a one-word
        // string as written only lets the checks refuse more.
        $words = '';
        $verbatim = false;

        for ($i = 0; $i < $length; ++$i) {
            $char = $sql[$i];
            $end = in_array($char, ["'", '"', '`'], true) ? $this->quotedEnd($sql, $i, $length, $hasParams) : $this->commentEnd($sql, $i, $length, $hasParams);

            if ($end !== null) {
                $run = substr($sql, $i, $end - $i);

                if ($multibyte && $char === '`' && preg_match('/[\x80-\xFF]/', $run) === 1) {
                    throw $this->multibyteRefusal();
                }

                $segments[] = [$run];

                if (!$verbatim && ($char === "'" || $char === '"') && str_contains($run, '\\')) {
                    $verbatim = true;
                    $statements .= substr($sql, $i);
                    $words .= substr($sql, $i);
                } elseif (!$verbatim) {
                    $statements .= ' ';
                    $words .= $char !== "'" && preg_match('/\A([`"])[A-Za-z0-9_$]+\1\z/', $run) === 1 ? $run : ' ';
                }

                $i = $end - 1;

                continue;
            }

            if ($multibyte && ord($char) >= 0x80) {
                throw $this->multibyteRefusal();
            }

            if (!$verbatim) {
                $statements .= $char;
                $words .= $char;
            }

            if ($isNamed && $char === ':' && preg_match('/\G:([A-Za-z_][A-Za-z0-9_]*)/', $sql, $match, 0, $i) === 1) {
                if (!array_key_exists($match[1], $named)) {
                    throw new WordPressDatabaseException(sprintf('No value was given for the named parameter ":%s".', $match[1]));
                }

                $segments[] = [null, $named[$match[1]], $sql[$i + strlen($match[0])] ?? ''];
                $i += strlen($match[0]) - 1;

                continue;
            }

            if (!$isNamed && $char === '?' && array_key_exists($position, $positional)) {
                $segments[] = [null, $positional[$position++], $sql[$i + 1] ?? ''];

                continue;
            }

            $segments[] = [$char];
        }

        $this->assertNoSetStatement($statements);
        $this->assertNoCharsetChange($words);

        if (!$hasParams) {
            return $sql;
        }

        $out = '';
        foreach ($segments as $segment) {
            $out .= $segment[0] ?? $this->apart($this->literal($segment[1]), $out, $segment[2]);
        }

        return $out;
    }

    /**
     * The SQL literal of one bound value.
     *
     * A string is quoted and escaped by `$wpdb->_real_escape()`, which runs
     * `mysqli_real_escape_string()` with the connection charset and then
     * swaps every `%` of the value for wpdb's placeholder-escape string. wpdb
     * turns that string back into `%` in its `query` filter, which every path
     * of this adapter runs through (`query()`, `get_row()`, `get_results()`),
     * and the adapter does the same swap on the final SQL, so the value
     * reaches the database as given. Ints, floats (a DOUBLE literal, see
     * {@see doubleLiteral()}), bools (`1`/`0`) and null (`NULL`) are written
     * bare. Any other type, a non-finite float and a `Stringable` object
     * included, has no literal and is refused.
     *
     * @throws WordPressDatabaseException
     */
    private function literal(mixed $value): string
    {
        return match (true) {
            $value === null => 'NULL',
            is_bool($value) => $value ? '1' : '0',
            is_int($value) => (string) $value,
            is_float($value) && is_finite($value) => $this->doubleLiteral($value),
            is_string($value) => "'" . $this->wpdb->_real_escape($value) . "'",
            is_float($value) => throw new WordPressDatabaseException(sprintf('A non-finite float (%s) has no SQL literal and cannot be bound.', var_export($value, true))),
            default => throw new WordPressDatabaseException(sprintf('A parameter of type %s cannot be bound: only null, bool, int, float and string can.', get_debug_type($value))),
        };
    }

    /**
     * A float as a DOUBLE literal: the fewest significant digits that read
     * back as the same float, always with an exponent (`0.1` is `1.0E-1`,
     * a negative zero `-0.0E+0`).
     *
     * MySQL and MariaDB type a number with an exponent as DOUBLE and one
     * without as DECIMAL, so `10 % 0.1` and `10 % 1.0E-1` differ; the exponent
     * keeps the bound float a DOUBLE. `sprintf()` with `E` ignores the locale
     * and `serialize_precision`, unlike `var_export()` and a string cast.
     */
    private function doubleLiteral(float $value): string
    {
        if ($value === 0.0) {
            // sprintf() drops the sign of a negative zero.
            return fdiv(1.0, $value) < 0 ? '-0.0E+0' : '0.0E+0';
        }

        // Seventeen significant digits always read back as the same float.
        for ($digits = 1; $digits < 16; ++$digits) {
            $literal = sprintf('%.' . $digits . 'E', $value);

            if ((float) $literal === $value) {
                return $literal;
            }
        }

        return sprintf('%.16E', $value);
    }

    /**
     * Put a space between a literal and the character on either side of it
     * when the two would otherwise read as one token: a quote, a word
     * character, a dot or another placeholder. Never after a `-`: a space
     * there would turn `--` into a comment opener.
     */
    private function apart(string $literal, string $before, string $after): string
    {
        return ($this->joins(substr($before, -1)) ? ' ' : '') . $literal . ($this->joins($after) ? ' ' : '');
    }

    private function joins(string $char): bool
    {
        return $char !== '' && !ctype_space($char) && !str_contains('(),;=<>!+-*/%|&^~', $char);
    }

    /**
     * Offset just past the comment that opens at `$start`, or null when no
     * comment opens there. Mirrors the MySQL and MariaDB lexer, so text the
     * server reads as SQL is never taken for a comment and a comment never
     * hides a placeholder the server would read.
     *
     * An executable comment (`/*!`, `/*M!`) is SQL to the server: it is
     * refused when params are given, and without params it is not a comment
     * here either, so its text is read as SQL.
     *
     * `--` followed by a byte above 0x7F is refused when params are given:
     * whether that byte is whitespace depends on the connection charset
     * (latin1 reads 0xA0 as a space).
     *
     * @throws WordPressDatabaseException on an executable comment (`/*!`, `/*M!`), or `--` followed by a byte above 0x7F, when params are given
     */
    private function commentEnd(string $sql, int $start, int $length, bool $hasParams): ?int
    {
        $char = $sql[$start];
        $next = $sql[$start + 1] ?? '';

        if ($hasParams && $char === '-' && $next === '-' && ord($sql[$start + 2] ?? "\0") >= 0x80) {
            throw new WordPressDatabaseException('"--" followed by a byte above 0x7F is refused in SQL with parameters: whether it opens a comment depends on the connection charset (latin1 reads 0xA0 as a space).');
        }

        if ($char === '#' || ($char === '-' && $next === '-' && $this->endsDoubleDash($sql[$start + 2] ?? ''))) {
            $newline = strpos($sql, "\n", $start);

            return $newline === false ? $length : $newline;
        }

        if ($char !== '/' || $next !== '*') {
            return null;
        }

        if (preg_match('/\G\/\*M?!/i', $sql, $match, 0, $start) === 1) {
            if (!$hasParams) {
                return null;
            }

            throw new WordPressDatabaseException('An executable comment (/*! or /*M!) is refused in SQL with parameters: the server reads its text as SQL.');
        }

        $close = strpos($sql, '*/', $start + 2);

        return $close === false ? $length : $close + 2;
    }

    /**
     * Refuse `SET STATEMENT ... FOR`.
     *
     * It runs one statement under another `sql_mode`, and MariaDB reports that
     * statement's `NO_BACKSLASH_ESCAPES` in the reply while the session goes
     * back to its own mode. mysqli keeps the reported flag until the next
     * round trip, so the next value `$wpdb->_real_escape()` quotes is escaped
     * for the wrong mode and can leave its literal. `$statements` is the SQL
     * with its literals and comments blanked by the walker, so the words are
     * matched only where the server reads them as SQL. Between the two words
     * anything in {@see GAP} may stand: the opening marker of an executable
     * comment (`SET/*!STATEMENT`), a byte above 0x7F that latin1 reads as a
     * space, or a `--` comment the walker kept.
     *
     * @throws WordPressDatabaseException
     */
    private function assertNoSetStatement(string $statements): void
    {
        if (preg_match('~\bSET' . self::GAP . '+STATEMENT\b~is', $statements) === 1) {
            throw new WordPressDatabaseException('SET STATEMENT is refused: it changes the sql_mode for one statement and leaves the connection escaping the next bound value for the wrong mode.');
        }
    }

    /**
     * Refuse a `SET` statement that changes the connection charset: `NAMES`,
     * `CHARACTER SET`, `CHARSET`, or an assignment to `character_set_client`,
     * `character_set_connection`, `character_set_results` or
     * `collation_connection` in any scope (plain, `SESSION`, `LOCAL`,
     * `GLOBAL`, `PERSIST`, `@@`, `@@session.` and the like), with `=` or `:=`,
     * alone or anywhere in the list.
     *
     * Sent as a query, such a statement changes the charset the server reads
     * without telling mysqli, so `$wpdb->_real_escape()` keeps escaping each
     * bound value for the charset mysqli knows: after `SET NAMES gbk` a bound
     * `0xbf 0x27` is escaped for utf8mb4 and read as GBK, and its quote ends
     * the literal. `wpdb::set_charset()` and `DB_CHARSET` go through
     * `mysqli_set_charset()`, which mysqli does know. A charset change the
     * server runs from text the walker reads as a literal
     * (`PREPARE s FROM @q` then `EXECUTE s`, or MariaDB's `EXECUTE IMMEDIATE 'SET NAMES gbk'`
     * in one query) is not seen, nor is a stored routine or trigger body that
     * starts without `BEGIN` (`CREATE PROCEDURE p() SET NAMES gbk`, whose
     * `CALL` leaves `character_set_results` changed); that SQL is written by
     * its author, since a bound value never reaches this check, and stays a
     * host limit. The list after a statement-level `SET` is read to the end
     * of the SQL, so a later clause of the same compound block that names
     * one of the four variables after a comma is refused too: a known false
     * positive that fails closed.
     *
     * `$words` is the SQL as {@see bind()} walked it: literals and comments
     * blanked, except a backtick or double-quoted run that is one plain word
     * (an identifier, and a double-quoted one under `ANSI_QUOTES`), an
     * executable comment kept as SQL, and from a quoted run that
     * holds a backslash on, the rest as written. Only a statement-level `SET`
     * is read: one where a statement starts, with only whitespace, comments
     * and executable comment markers before it. A statement starts at the
     * start of the SQL, after a `;`, and where a compound statement (a
     * MariaDB `BEGIN NOT ATOMIC`, `IF`, `CASE`, `WHILE`, `LOOP`, `REPEAT` or
     * `FOR` block, or a handler) holds one: after `BEGIN`, `ATOMIC`, `THEN`,
     * `ELSE`, `DO`, `LOOP`, `REPEAT` and the condition list of
     * `HANDLER FOR`, whose condition names may be quoted (`` `c-x` ``, or
     * `"c-x"` under `ANSI_QUOTES`). So the `SET` of `UPDATE t SET names = 1` is a clause and
     * never matches, nor does a column of that clause named like one of the
     * four variables. `BEGIN`, `ATOMIC` and `DO` are non-reserved, so a
     * table or alias with that name right before an `UPDATE`'s `SET`
     * (`UPDATE t do SET names = 1`) reads as a boundary and is refused: a
     * known false positive that fails closed.
     *
     * @throws WordPressDatabaseException
     */
    private function assertNoCharsetChange(string $words): void
    {
        $gap = self::GAP;
        // A handler condition: SQLSTATE [VALUE] with its literal (blanked, or
        // as written after a backslash run), NOT FOUND, a condition name in
        // backticks or double quotes as the walker kept it, or one word
        // (SQLWARNING, SQLEXCEPTION, an error code, a condition name) that is
        // not SET. A quoted name the walker blanked is no text at all, so a
        // condition may be empty: the SET after it still starts the
        // handler's statement.
        $condition = '(?:SQLSTATE(?:' . $gap . '+VALUE)?(?:' . $gap . "*'[^']*')?|NOT" . $gap . '+FOUND|(?:`[^`]*`)+|(?:"[^"]*")+|(?!SET(?![\w$]))[\w$]+)?';
        $boundary = '~\A|;|\b(?:BEGIN|ATOMIC|THEN|ELSE|DO|LOOP|REPEAT)\b|\bHANDLER' . $gap . '+FOR(?![\w$])' . $gap . '*' . $condition . '(?:' . $gap . '*,' . $gap . '*' . $condition . ')*~is';

        preg_match_all($boundary, $words, $boundaries, PREG_OFFSET_CAPTURE);

        foreach ($boundaries[0] as [$text, $offset]) {
            // The list is read to the end of the SQL, not to the next `;`: an
            // executable comment the server skips (`/*M!999999 ;*/`) is kept
            // as text here, and a `;` inside it must not end the list early.
            // wpdb runs one statement, so a later statement can only be part
            // of a compound block; reading on into it refuses more, never less.
            if (preg_match('~\G' . $gap . '*SET\b(.*)~is', $words, $match, 0, $offset + strlen($text)) !== 1) {
                continue;
            }

            // NAMES, CHARACTER SET and CHARSET as an item of the list: right
            // after SET or after a comma.
            $item = preg_match('~(?:\A|,)' . $gap . '*(?:NAMES|CHARSET|CHARACTER' . $gap . '+SET)\b~is', $match[1]) === 1;
            // Any of the four variables before = or :=, whatever its scope,
            // bare, in backticks or in double quotes (an identifier under
            // ANSI_QUOTES).
            $variable = preg_match('~(?<![\w$])([`"]?)(?:character_set_(?:client|connection|results)|collation_connection)\1' . $gap . '*:?=~is', $match[1]) === 1;

            if ($item || $variable) {
                throw new WordPressDatabaseException('A SET that changes the connection charset (SET NAMES, SET CHARACTER SET, SET CHARSET, or character_set_client, character_set_connection, character_set_results or collation_connection) is refused: mysqli would keep escaping bound values for the old charset. Change the charset with wpdb::set_charset() or DB_CHARSET, which go through mysqli_set_charset().');
            }
        }
    }

    /**
     * Whether the connection charset may have multibyte characters whose
     * trail byte is an ASCII byte (Big5, CP932, GBK, GB18030, SJIS): such a
     * trail byte can be `` ` `` (0x60) or `\` (0x5C), which the walker, reading
     * bytes, would take for a quote or an escape the server does not see.
     * Only the charsets in {@see SAFE_CHARSETS} are known not to; any other
     * value, empty or unknown, counts as one of them.
     *
     * The charset is read from the mysqli connection
     * (`mysqli_character_set_name()`), because `wpdb::set_charset()` changes
     * the connection and leaves `$wpdb->charset`, the configured name, as it
     * was. The property is read too, and either one outside the safe list
     * counts: a drop-in with no mysqli connection, or with one that is not
     * open, is judged by the property alone. A `SET NAMES` sent as a query
     * is not seen by mysqli, by this check or by the escape of a bound
     * value: the adapter refuses it (see {@see assertNoCharsetChange()}), and
     * one sent through `$wpdb->query()` outside the adapter is a host limit.
     * A multi-connection drop-in may send the statement to a handle other
     * than the one in `$dbh`; see WP-012.
     */
    private function hasAsciiTrailBytes(): bool
    {
        $connection = $this->mysqli();
        // A drop-in wpdb may leave the property unset.
        $charsets = [\is_string($this->wpdb->charset) ? $this->wpdb->charset : ''];

        if ($connection instanceof mysqli) {
            try {
                $charsets[] = mysqli_character_set_name($connection);
            } catch (Error) {
                // A connection that is not open is judged by the property;
                // a query on it fails in wpdb.
            }
        }

        foreach ($charsets as $charset) {
            if (!in_array(strtolower($charset), self::SAFE_CHARSETS, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The mysqli connection of `$wpdb`, or null. wpdb keeps it in the
     * protected property `$dbh` (its `__get()` hands it out); it is read in
     * the scope of wpdb, so a drop-in that holds something else there, or
     * declares no such property, gives null.
     */
    private function mysqli(): ?mysqli
    {
        $connection = $this->handle();

        return $connection instanceof mysqli ? $connection : null;
    }

    /**
     * The handle in the protected property `$dbh` of `$wpdb`, whatever it
     * is, or null when there is none.
     */
    private function handle(): mixed
    {
        $read = Closure::bind(static fn (wpdb $wpdb): mixed => $wpdb->dbh ?? null, null, wpdb::class);

        return $read instanceof Closure ? $read($this->wpdb) : null;
    }

    private function multibyteRefusal(): WordPressDatabaseException
    {
        return new WordPressDatabaseException('A byte above 0x7F outside a quoted string is refused in SQL with parameters on a connection charset whose characters can end in an ASCII byte (Big5, CP932, GBK, GB18030, SJIS, or any charset not known to be safe): bind the text instead.');
    }

    /**
     * `--` opens a comment only when whitespace, a control character or the end of the SQL follows it.
     */
    private function endsDoubleDash(string $char): bool
    {
        return $char === '' || ord($char) <= 0x20 || ord($char) === 0x7F;
    }

    /**
     * Offset just past the quoted run that opens at `$start`; a doubled quote stays inside it.
     *
     * Whether a backslash escapes the quote after it depends on the session
     * `sql_mode`: `NO_BACKSLASH_ESCAPES` makes it a plain character in a
     * string, and `ANSI_QUOTES` turns a `"` run into an identifier, where it
     * never escapes. The walker cannot know the mode, and a run that ends in
     * one place for it and in another for the server lets a bound value out
     * of its literal. So a backslash inside a `'` or `"` run of the SQL text
     * is refused when params are given; a doubled quote is read alike in
     * every mode, and a backtick run never takes a backslash as an escape.
     *
     * @throws WordPressDatabaseException on a backslash inside a `'` or `"` run when params are given
     */
    private function quotedEnd(string $sql, int $start, int $length, bool $hasParams): int
    {
        $quote = $sql[$start];

        for ($i = $start + 1; $i < $length; ++$i) {
            if ($hasParams && $sql[$i] === '\\' && $quote !== '`') {
                throw new WordPressDatabaseException(sprintf(
                    'A backslash inside a %s-quoted run of SQL with parameters is refused: the server reads it by the session sql_mode, which the binding cannot know. Double the quote (%s) or bind the value instead.',
                    $quote,
                    $quote . $quote,
                ));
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

    /**
     * Runs the works of a transaction that ended, in the order of
     * registration, and tells each one whether it was committed. What a work
     * asks for while the list runs, in a transaction of its own or outside
     * one, goes to the end of the same list, also when another plugin's
     * adapter asks.
     *
     * @param array<mixed> $works
     */
    private function settle(array $works, bool $committed): void
    {
        $next = [];

        foreach ($works as $work) {
            if ($work instanceof Closure) {
                $next[] = [$work, $committed];
            }
        }

        $pending = $this->transactionState ?? $this->alone;

        if (\is_array($pending->running ?? null)) {
            $pending->running = [...$pending->running, ...$next];

            return;
        }

        $pending->running = $next;

        try {
            while ($pending->running !== []) {
                [$work, $ended] = array_shift($pending->running);
                $work($ended);
            }
        } finally {
            $pending->running = null;
        }
    }

    /**
     * The transaction state of the connection, kept on the `$wpdb` object.
     *
     * Each plugin on a site builds its own adapter, in its own container,
     * over the one global `$wpdb`: one MySQL session. Kept per adapter, a
     * second plugin's boundary inside the first one's would send
     * `START TRANSACTION`, which commits the open transaction implicitly.
     * Kept on the connection, every adapter sees the same depth, so that
     * boundary is a savepoint, and its name, from the shared depth, is unique
     * on the connection.
     *
     * The state is a protocol between the copies of this package that the
     * plugins on a site bundle: the property `middaglib_transaction_state`
     * of `$wpdb` holds a `stdClass` with only PHP's own types, so a plugin that
     * renames the classes of its copy reads it too:
     *
     * - `version` (int, {@see STATE_VERSION}) and `by` (string, the plugin that
     *   wrote the object);
     * - `depth` (int, how many boundaries are open), `ended` (bool, whether the
     *   server ended the transaction), `session` (?int) and `rollbackOnTimeout`
     *   (?bool);
     * - `joined` (bool): the outermost boundary is a savepoint in a transaction
     *   that the library did not open;
     * - `frames`: one `stdClass` for each open boundary, with `plugin` (its
     *   table prefix), `failure` (the first `Throwable` that ends it, or null)
     *   and `works` (how many works waited when it opened);
     * - `works` (the closures that wait for the commit) and `running` (the list
     *   that runs now, or null);
     * - `listeners`: one closure for each copy, by the name of the class of its
     *   list ({@see listen()}). It receives a word and the `depth` that results:
     *   `open`, `join` (the outermost one, inside a transaction of other code),
     *   `commit`, `rollback`, `unknown`, or `over` (no transaction of other code
     *   is open any more).
     *
     * The shape does not change in the 2.x, and `version`, `depth`, `ended` and
     * `by` keep their name and meaning in every version. Only this class
     * writes the object. The property is set when it is unset or null; a value
     * of any other kind, or a state of another version, is left as it is, and
     * this adapter opens no boundary (see {@see transaction()}), since the copy
     * that left it may hold an open transaction that a `START TRANSACTION`
     * would commit.
     *
     * The supported WordPress versions are 7.0 to 7.2 (see the README),
     * where `wpdb` is `#[AllowDynamicProperties]` (it is from 6.1), so the
     * property raises no PHP 8.2 deprecation, and `wpdb::__set()` and
     * `__get()` pass it through.
     */
    private function sharedState(wpdb $wpdb): ?stdClass
    {
        $state = $wpdb->{SeenTransactionState::PROPERTY} ?? null;

        if ($state === null) {
            $state = new stdClass();
            $state->version = self::STATE_VERSION;
            $state->by = $this->component;
            $state->depth = 0;
            $state->ended = false;
            $state->session = null;
            $state->rollbackOnTimeout = null;
            $state->joined = false;
            $state->frames = [];
            $state->works = [];
            $state->running = null;
            $state->listeners = [];
            // @phpstan-ignore property.notFound (wpdb is #[AllowDynamicProperties]: the state lives on the connection)
            $wpdb->{SeenTransactionState::PROPERTY} = $state;

            return $state;
        }

        $known = $state instanceof stdClass
            && ($state->version ?? null) === self::STATE_VERSION
            && \is_int($state->depth ?? null)
            && \is_bool($state->ended ?? null)
            && \is_bool($state->joined ?? null)
            && \is_array($state->frames ?? null)
            && \is_array($state->works ?? null)
            && \is_array($state->listeners ?? null);

        return $known ? $state : null;
    }

    /**
     * Leaves in the state the function that keeps the framework's list of this
     * copy ({@see AfterCommit}) at the depth of the connection, so an e-mail, a
     * call to another system and the cache of this plugin know of a boundary of
     * another plugin too. One that is already there stays: only who puts it
     * there opens the list for the boundaries that are open.
     */
    private function listen(): void
    {
        $state = $this->transactionState;

        if (!$state instanceof stdClass || isset($state->listeners[AfterCommitQueue::class])) {
            return;
        }

        $queue = AfterCommit::queue($this->wpdb);
        $late = new LateClearings($this->wpdb);
        // One with no boundary open: the server is asked once for each, and for nothing else of the cache.
        $queue->whenCleared(function (callable $work, string $name) use ($late): void {
            if ($this->isInsideAnother()) {
                $late->keep([$name => $work]);
            }
        });
        $listener = new AfterCommitListener($queue, $late);
        $listener->follow($state->joined ? 'join' : 'unknown', $state->depth);
        $state->listeners[AfterCommitQueue::class] = $listener->follow(...);
    }

    /**
     * Tells every copy that a boundary opened or ended. The state has the new
     * depth already. One that fails stops no other.
     */
    private function tell(stdClass $state, string $word): void
    {
        foreach ($state->listeners as $listener) {
            try {
                if ($listener instanceof Closure) {
                    $listener($word, $state->depth);
                }
            } catch (Throwable $throwable) {
                LoggerWithoutContainer::create()->error('A copy of the library could not follow the transaction: {exception}', ['exception' => $throwable]);
            }
        }
    }

    /**
     * @template T
     *
     * @param callable(ConnectionAdapterInterface): T $work
     *
     * @return T
     */
    private function boundary(callable $work): mixed
    {
        // The outermost call owns the real transaction; a nested call runs in a
        // SAVEPOINT, so the failure of another plugin rolls back only its own
        // work. A failure of this plugin ends every boundary of this plugin.
        $state = $this->transactionState ?? throw $this->anotherFormat();
        $depth = $state->depth;
        // Random, so no savepoint of other code has the same name, which would replace this one.
        $savepoint = 'wp_adapter_sp_' . $depth . '_' . bin2hex(random_bytes(4));

        if ($depth > 0 && $state->ended) {
            throw $this->refusal('The transaction was ended by the server, and part of the work may be saved; no boundary opens in it.');
        }

        if ($depth === 0) {
            // A START TRANSACTION would save what other code has open.
            $state->joined = ServerTransaction::isOpen($this->wpdb);

            if ($state->joined) {
                ServerTransaction::waitsForACommit($this->wpdb);
            } else {
                $this->tell($state, 'over');
                $this->control('START TRANSACTION');
            }

            $state->ended = false;

            try {
                $state->session = $this->sessionId();
            } catch (Throwable $throwable) {
                // A drop-in without mysqli that throws on SELECT
                // CONNECTION_ID(): the transaction is open already, so it is
                // rolled back with a plain ROLLBACK, as on any other failure
                // of the session check (see control()). One of other code
                // stays, and nothing was written in it.
                if (!$state->joined) {
                    $this->wpdb->query('ROLLBACK');
                }

                throw new WordPressDatabaseException('The database session of the new transaction could not be read; nothing of the work ran.', 0, $throwable);
            }
        }

        $this->control('SAVEPOINT ' . $savepoint, null, true);
        $this->openFrame($state);
        $this->tell($state, $state->joined && $depth === 0 ? 'join' : 'open');

        try {
            $result = $work($this);

            if ($state->depth !== $depth + 1 || \count($state->frames) !== $depth + 1) {
                // Nobody knows which work belongs to which boundary: none is saved.
                $state->ended = true;
            }

            $first = $this->firstFailure($depth);

            if ($first instanceof Throwable && !$state->ended) {
                // An inner part failed and the work caught it: nothing is saved.
                throw $first;
            }
        } catch (Throwable $throwable) {
            $first = $this->firstFailure($depth) ?? $throwable;
            // What the failed work registered goes with its rollback.
            $this->closeFrame($state, $depth, false);
            $this->failOwnFrames($state, $first);
            $undone = false;

            try {
                $this->undo($state, $depth, $savepoint, $throwable);
                $undone = !$this->endedByNow();
            } finally {
                $this->tell($state, $undone ? 'rollback' : 'unknown');
            }

            if ($depth === 0 && !$undone && !$throwable instanceof MiddagPersistenceException) {
                // Whoever called receives an exception of the application, which does not say it.
                LoggerWithoutContainer::create()->error('The server ended the transaction of the plugin "{plugin}" before its end, and then the work failed. Part of the work may be saved. Look before you do it again: {exception}', ['plugin' => $this->component, 'exception' => $throwable]);
            }

            throw $throwable;
        }

        $first = $this->firstFailure($depth);
        $this->closeFrame($state, $depth, true);

        if ($depth > 0) {
            try {
                $this->control('RELEASE SAVEPOINT ' . $savepoint, null, true);
            } catch (Throwable $throwable) {
                $this->tell($state, 'unknown');

                throw $throwable;
            }

            $this->tell($state, $state->ended ? 'unknown' : 'commit');

            return $result;
        }

        if ($state->joined) {
            return $this->leaveTheTransactionOfTheOther($state, $savepoint, $first, $result);
        }

        $works = $state->works;
        $state->works = [];
        $released = null;

        if (!$state->ended) {
            try {
                // Gone when the server ended the transaction, even through a
                // statement sent past the adapter whose error wpdb swallowed.
                $this->control('RELEASE SAVEPOINT ' . $savepoint, null, true);
            } catch (WordPressDatabaseException $wordPressDatabaseException) {
                // control() rolled the transaction back already.
                $state->ended = true;
                $released = $wordPressDatabaseException;
            }
        }

        if ($state->ended) {
            try {
                if (!$released instanceof WordPressDatabaseException) {
                    $this->control('ROLLBACK');
                }
            } finally {
                $this->tell($state, 'unknown');
                $this->settle($works, false);
            }

            throw new WordPressDatabaseException('The transaction was ended by the server inside the boundary, which does not commit: work before and after that point may be committed.', 0, $released ?? $first);
        }

        try {
            $this->control('COMMIT', null, true);
        } catch (Throwable $throwable) {
            $this->tell($state, 'unknown');
            $this->settle($works, false);

            throw $throwable;
        }

        // The cache first: a work that runs now may read it.
        $this->tell($state, 'commit');
        $this->settle($works, true);

        return $result;
    }

    /**
     * Whether other code has a transaction open, or the server does not say
     * that none is.
     */
    private function isInsideAnother(): bool
    {
        try {
            $open = ServerTransaction::isOpen($this->wpdb);

            if ($open) {
                // For its line in the log, when `autocommit` is off.
                ServerTransaction::waitsForACommit($this->wpdb);
            } elseif ($this->transactionState instanceof stdClass) {
                $this->tell($this->transactionState, 'over');
            }

            return $open;
        } catch (WordPressDatabaseException) {
            return true;
        }
    }

    /**
     * The one place that opens a boundary in the state.
     */
    private function openFrame(stdClass $state): void
    {
        $frame = new stdClass();
        $frame->plugin = $this->tables->pluginPrefix();
        $frame->failure = null;
        $frame->works = \count($state->works);
        $state->frames[] = $frame;
        ++$state->depth;
    }

    /**
     * The one place that closes the boundary at `$depth`, and any left open
     * inside it. The works of one that failed leave with it.
     */
    private function closeFrame(stdClass $state, int $depth, bool $keepWorks): void
    {
        $frame = $state->frames[$depth] ?? null;

        if (!$keepWorks) {
            $state->works = \array_slice($state->works, 0, $frame instanceof stdClass ? $frame->works : 0);
        }

        $state->frames = \array_slice($state->frames, 0, $depth);
        $state->depth = $depth;
    }

    /**
     * A failure of this plugin ends every open boundary of this plugin, and
     * never the ones of another.
     */
    private function failOwnFrames(stdClass $state, Throwable $failure): void
    {
        foreach ($state->frames as $frame) {
            if ($frame->plugin === $this->tables->pluginPrefix()) {
                $frame->failure ??= $failure;
            }
        }
    }

    /**
     * Rolls back a boundary that failed. The outermost one goes back to its own
     * savepoint first: when that is gone, the server had ended the transaction
     * before, by a statement sent past the adapter, and what the work wrote
     * until there may be saved. The caller has to know it.
     */
    private function undo(stdClass $state, int $depth, string $savepoint, Throwable $failure): void
    {
        if ($depth > 0) {
            $this->control('ROLLBACK TO SAVEPOINT ' . $savepoint, $failure, true);

            return;
        }

        if ($state->joined) {
            try {
                $this->control('ROLLBACK TO SAVEPOINT ' . $savepoint, $failure, true);
            } catch (WordPressDatabaseException $wordPressDatabaseException) {
                throw new WpOuterTransactionEndedException($wordPressDatabaseException);
            }

            return;
        }

        if (!$state->ended) {
            try {
                $this->control('ROLLBACK TO SAVEPOINT ' . $savepoint, $failure, true);
            } catch (WordPressDatabaseException $wordPressDatabaseException) {
                // control() sent the ROLLBACK already.
                if ($this->endedByNow()) {
                    // The session changed, and that error says what it means.
                    throw $wordPressDatabaseException;
                }

                throw new WordPressDatabaseException('The work failed, and the server had already ended its transaction: part of the work may be saved.', 0, $wordPressDatabaseException);
            }
        }

        $this->control('ROLLBACK', $failure, true);
    }

    /**
     * The end of an outermost boundary that is a savepoint in a transaction of
     * other code: who opened it saves it or undoes it, so no `COMMIT` and no
     * plain `ROLLBACK` leaves from here.
     *
     * @template T
     *
     * @param T $result
     *
     * @return T
     */
    private function leaveTheTransactionOfTheOther(stdClass $state, string $savepoint, ?Throwable $first, mixed $result): mixed
    {
        $left = false;

        try {
            if ($state->ended) {
                $this->undo($state, 0, $savepoint, $first ?? new WordPressDatabaseException('The boundaries of the work do not match.'));

                throw new WordPressDatabaseException('The transaction was ended by the server inside the boundary, which does not commit: work before and after that point may be committed.', 0, $first);
            }

            try {
                $this->control('RELEASE SAVEPOINT ' . $savepoint, $first, true);
            } catch (WordPressDatabaseException $wordPressDatabaseException) {
                throw new WpOuterTransactionEndedException($wordPressDatabaseException);
            }

            $left = true;

            return $result;
        } finally {
            $this->tell($state, $left ? 'commit' : 'unknown');
        }
    }

    /**
     * The refusal beside a copy of this package that keeps the state in
     * another format.
     */
    private function anotherFormat(): WordPressDatabaseException
    {
        return new WordPressDatabaseException(SeenTransactionState::on($this->wpdb)->anotherFormat($this->component));
    }

    /**
     * The refusal of a call that came after the server ended the transaction,
     * with the first failure as its previous.
     */
    private function refusal(string $message): WordPressDatabaseException
    {
        return new WordPressDatabaseException($message, 0, $this->firstFailure($this->transactionDepth() - 1));
    }

    /**
     * The first failure of a part of this plugin inside the boundary at `$depth`.
     */
    private function firstFailure(int $depth): ?Throwable
    {
        $failure = ($this->transactionState->frames[$depth] ?? null)?->failure;

        return $failure instanceof Throwable ? $failure : null;
    }

    /**
     * Checks a write in an open transaction before it is sent: once the
     * server ended the transaction, a write would run in autocommit and stay
     * whatever the outermost boundary does, so it is refused.
     */
    private function beforeWrite(): void
    {
        $state = $this->transactionState;

        if (!$state instanceof stdClass) {
            $seen = SeenTransactionState::on($this->wpdb);

            if ($seen->ended || $seen->depth === null) {
                throw new WordPressDatabaseException(sprintf('The write is refused: %s, and what is written now could be saved alone. %s', $seen->ended ? 'the server ended the transaction that ' . $seen->plugin() . ' opened' : 'nobody can tell whether a transaction is open', $this->anotherFormat()->getMessage()));
            }

            return;
        }

        if ($state->depth === 0) {
            return;
        }

        if ($state->ended) {
            throw $this->refusal('The transaction was ended by the server, and part of the work may be saved; a write now would run outside it, so it is refused until the outermost boundary ends.');
        }

        $this->assertSession();
    }

    /**
     * Checks a write in an open transaction after it ran, failed or not: wpdb
     * may have run it again on a new session.
     */
    private function afterWrite(): void
    {
        if ($this->transactionState instanceof stdClass && $this->transactionState->depth > 0) {
            $this->assertSession();
        }
    }

    /**
     * Runs a transaction control statement. Inside an open transaction a
     * failure means the server ended it, which marks it so the outermost
     * call cannot commit. With `$inSession`, the statement belongs to the
     * open transaction: the session is checked before it and after it (see
     * {@see assertSession()}).
     *
     * A statement of the open transaction (`$inSession`) that fails, or
     * that the session check stops before or after it, rolls back the whole
     * transaction with a plain `ROLLBACK` sent through `$wpdb->query()`
     * before the exception is thrown, and marks it ended in a nested frame:
     * a nested frame that cannot roll back to its own savepoint on the
     * recorded session escalates to the full rollback, since the outer
     * frames can no longer commit either. Without it the session that holds
     * the transaction would keep it open, with its locks, while the depth is
     * back at 0, and the next `START TRANSACTION` on it would commit the
     * failed work. That `ROLLBACK` is sent whatever the session check found:
     * on a session wpdb replaced it is a no-op, since the new session runs
     * in autocommit, and a read/write-splitting drop-in (HyperDB,
     * LudicrousDB) reads it as a write, as it reads any statement that is
     * not a `SELECT`, `SHOW`, `DESCRIBE` or `EXPLAIN`, so it sends it to the
     * primary, which holds the transaction, even after a read inside the
     * boundary pointed `$wpdb->dbh` at a replica. A drop-in that sends it
     * elsewhere leaves the transaction open until its connection to the
     * primary closes, which rolls it back. A `ROLLBACK` that itself failed
     * is not sent again. A statement whose `$wpdb->query()` throws instead
     * of returning false (a `query` filter, a drop-in, mysqli strict
     * reporting) is handled the same way, and its exception is rethrown.
     */
    private function control(string $sql, ?Throwable $previous = null, bool $inSession = false): void
    {
        $sent = false;

        try {
            if ($inSession) {
                $this->assertSession($previous);
            }

            $sent = true;

            if ($this->wpdb->query($sql) === false) {
                $this->markEnded();

                // The savepoint is gone: a direct statement, or the server, ended the transaction.
                throw new WordPressDatabaseException(sprintf(str_contains($sql, ' SAVEPOINT ') ? 'The transaction statement %s failed: the server had already ended the transaction, and part of the work may be saved.' : 'The transaction statement %s failed.', $sql), 0, WpDatabaseError::cause($this->wpdb, $previous));
            }

            if ($inSession) {
                $this->assertSession($previous);
            }
        } catch (Throwable $throwable) {
            // A WordPressDatabaseException marked the transaction ended
            // already (see above and assertSession()); anything else thrown
            // by $wpdb->query() (a filter, a drop-in, mysqli strict
            // reporting) is a failure of the statement too.
            if (!$throwable instanceof WordPressDatabaseException) {
                $this->markEnded();
            }

            // The transaction of other code is not ours to undo.
            if ($inSession && !($this->transactionState->joined ?? false) && (!$sent || $sql !== 'ROLLBACK')) {
                $this->wpdb->query('ROLLBACK');
            }

            throw $throwable;
        }
    }

    /**
     * Asked again after a statement, which may have marked it.
     */
    private function endedByNow(): bool
    {
        return $this->transactionState instanceof stdClass && $this->transactionState->ended;
    }

    /**
     * A failed statement of an open transaction means that the server ended it.
     * The outermost boundary is closed in the state before its own statements
     * run, so for them this writes `false`: the `RELEASE`, the `COMMIT` and
     * {@see undo()} each take care of their own failure.
     */
    private function markEnded(): void
    {
        if ($this->transactionState instanceof stdClass) {
            $this->transactionState->ended = $this->transactionState->depth > 0;
        }
    }

    /**
     * Throws when the statements of the open transaction no longer run on
     * the session that started it, and marks the transaction ended.
     *
     * `wpdb::query()` reconnects on its own when the server dropped the
     * session (error 2006, or an empty handle: a `wait_timeout` passed
     * during a slow call, a restart, a failover, a `KILL`) and runs the
     * statement again on the new session. The server rolled the transaction
     * back with the old session, and the new one runs in autocommit: a write
     * there is committed at once, and a `COMMIT` there succeeds and commits
     * nothing. The session recorded at `START TRANSACTION` is compared before
     * and after each savepoint statement and the `COMMIT`, and before and
     * after each write while a transaction is open: a local call
     * (`mysqli_thread_id()`) on the mysqli handle of `$wpdb`. A drop-in that
     * keeps another handle there is asked `SELECT CONNECTION_ID()`, a query
     * per check; one that cannot answer it, or keeps no handle, is not
     * checked.
     *
     * The id is per server: a read/write-splitting drop-in (HyperDB,
     * LudicrousDB) that points the handle at a replica for a read inside a
     * boundary changes it, and so does a drop-in that cannot answer
     * `SELECT CONNECTION_ID()` there. The boundary then fails closed under
     * that drop-in: the next write or savepoint statement is refused, and
     * the boundary rolls the whole transaction back with a plain `ROLLBACK`,
     * which the drop-in sends to the primary that holds it (see
     * {@see control()}), and throws.
     * A new session after a restart or a failover may get the recorded id
     * again, and that reconnect is not seen here; the savepoint the
     * outermost boundary holds is gone with the old session, so its release
     * fails and the boundary still does not commit.
     */
    private function assertSession(?Throwable $previous = null): void
    {
        $state = $this->transactionState;
        $session = $state->session ?? null;

        if (!$state instanceof stdClass || !\is_int($session) || $this->sessionId() === $session) {
            return;
        }

        $state->ended = true;

        throw new WordPressDatabaseException('The database session changed inside the transaction (wpdb reconnected after the server dropped it): the transaction was ended by the server, and work before and after that point may be committed.', 0, $previous);
    }

    /**
     * The id of the database session `$wpdb` holds, or null when it is not
     * known.
     */
    private function sessionId(): ?int
    {
        $handle = $this->handle();

        if ($handle instanceof mysqli) {
            try {
                return mysqli_thread_id($handle);
            } catch (Error) {
                // A connection that is not open (closed, or never connected).
                return null;
            }
        }

        if (!\is_object($handle)) {
            return null;
        }

        $id = $this->wpdb->get_var('SELECT CONNECTION_ID()');

        return \is_numeric($id) ? (int) $id : null;
    }

    private function assertNoError(): void
    {
        if ($this->wpdb->last_error !== '') {
            throw $this->failure('wpdb query failed.');
        }
    }

    /**
     * The exception for a statement that failed. Its text is fixed: the one of
     * the server can hold what a person wrote, and is in the cause, with no
     * value ({@see WpDatabaseError}). Inside an open transaction
     * it first marks the transaction ended when the server rolled it back
     * whole: on a deadlock (1213), on a full lock table (1206), on
     * MariaDB's record changed since last read (1020, which
     * `innodb_snapshot_isolation`, ON by default from 11.8, answers), and
     * on a lock wait timeout (1205) only when `innodb_rollback_on_timeout`
     * is ON. With InnoDB's default (OFF)
     * the timeout rolls back the statement alone and the transaction goes
     * on. So a failure the work catches cannot let the outermost boundary
     * report a commit.
     */
    private function failure(string $message): MiddagPersistenceException
    {
        $state = $this->transactionState;
        $errno = $this->errno();
        $exception = new WordPressDatabaseException($message, $errno, WpDatabaseError::cause($this->wpdb));

        // ER_DUP_ENTRY, and the same failure with the name of the key.
        if ($errno === 1062 || $errno === 1586) {
            $exception = new MiddagDuplicateRecordException('A record with this key is already there.', 0, $exception);
        }

        // A statement that the database refused ends the boundaries of this
        // plugin too, also when the work catches it, and never the ones of
        // another plugin around or inside them.
        if ($state instanceof stdClass && $state->depth > 0) {
            $this->failOwnFrames($state, $exception);

            if (in_array($errno, [1213, 1206, 1020], true) || ($errno === 1205 && $this->rollsBackOnTimeout($state))) {
                $state->ended = true;
            }
        }

        return $exception;
    }

    /**
     * The error number of the statement that just failed: from the mysqli
     * handle of `$wpdb`, or, for a drop-in that keeps none, read from the
     * server's English message wpdb kept in `last_error`.
     */
    private function errno(): int
    {
        $connection = $this->mysqli();

        if ($connection instanceof mysqli) {
            try {
                // The connection keeps the error of a statement before when WordPress refuses one by itself.
                return mysqli_error($connection) === $this->wpdb->last_error ? mysqli_errno($connection) : 0;
            } catch (Error) {
                return 0;
            }
        }

        return match (true) {
            str_starts_with($this->wpdb->last_error, 'Duplicate entry ') => 1062,
            str_starts_with($this->wpdb->last_error, 'Deadlock found when trying to get lock') => 1213,
            str_starts_with($this->wpdb->last_error, 'Lock wait timeout exceeded') => 1205,
            str_starts_with($this->wpdb->last_error, 'The total number of locks exceeds the lock table size') => 1206,
            str_starts_with($this->wpdb->last_error, 'Record has changed since last read') => 1020,
            default => 0,
        };
    }

    /**
     * Whether the server rolls back the whole transaction on a lock wait
     * timeout (`innodb_rollback_on_timeout`, read-only at runtime), read
     * once per connection when a timeout first happens. Unknown counts as
     * ON, so the outermost boundary does not commit.
     */
    private function rollsBackOnTimeout(stdClass $state): bool
    {
        if (!\is_bool($state->rollbackOnTimeout ?? null)) {
            $value = $this->wpdb->get_var('SELECT @@innodb_rollback_on_timeout');
            $state->rollbackOnTimeout = !\in_array(strtoupper((string) $value), ['0', 'OFF'], true);
        }

        return $state->rollbackOnTimeout;
    }

    /**
     * Compile an equality WHERE clause from a column => value map. Each
     * column was checked by {@see assertColumns()} and is quoted through the
     * dialect, so a reserved word such as `order` is a column too. A null
     * value compiles to `IS NULL`, as `$wpdb->delete()` writes it, because
     * `= NULL` matches no row.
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
            if ($value === null) {
                $fragments[] = $this->dialect->quoteIdentifier($column) . ' IS NULL';

                continue;
            }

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
