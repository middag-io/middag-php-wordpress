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
use Middag\WordPress\Support\HookSupport;
use mysqli;
use mysqli_result;
use mysqli_sql_exception;
use wpdb;

/**
 * Runs one write of the library with the strict mode of the server, and leaves
 * the mode of the connection as WordPress made it.
 *
 * WordPress takes the strict mode off its connection. The server then saves an
 * empty value for a required column that the statement leaves out, and cuts or
 * changes a value that the column does not hold, with only a warning. That mode
 * belongs to the host and to every plugin, so only the statement carries the
 * strict one: the hint `SET_VAR` on MySQL, `SET STATEMENT ... FOR` on MariaDB.
 * The server refuses the write itself, so nothing of it stays and no transaction
 * is opened.
 *
 * The filter `query` of WordPress gives the statement: the other filters read it
 * as it was written, and a query that one of them sends is not touched.
 *
 * A drop-in that chooses the server by the table, such as HyperDB or LudicrousDB,
 * reads the table in the statement after that filter, and the hint of MySQL hides
 * it. There the write goes as it is, in the mode of the connection.
 *
 * @internal
 */
final class WpdbStrictWrite
{
    /** `INSERT`, `REPLACE` or `UPDATE`, after spaces and plain comments. */
    private const string WRITE = '~^((?:\s|/\*(?![!M+]).*?\*/|\#[^\n]*\n|--(?=\s)[^\n]*\n)*)(INSERT|REPLACE|UPDATE)\b(\s*/\*\+)?~is';

    /** @var array<int, string> the modes of each session of the server, by its id */
    private array $modes = [];

    public function __construct(private readonly wpdb $wpdb) {}

    /**
     * @param Closure(): (bool|int) $write      sends one write by `$wpdb`
     * @param ?mysqli               $connection the one that `$wpdb` holds, or null when a drop-in holds none
     *
     * @return bool|int what `$write` answers
     */
    public function run(Closure $write, ?mysqli $connection): bool|int
    {
        try {
            $maria = str_contains($connection->server_info ?? '', 'MariaDB');
            $modes = $maria || !$connection instanceof mysqli ? null : $this->strictModes($connection);
        } catch (Error) {
            // A connection that is not open: `$wpdb` opens another, or refuses.
            $connection = null;
        }

        if (!$connection instanceof mysqli || (!$maria && ($modes === null || $this->routesByTable()))) {
            return $write();
        }

        /** @var list<bool> $open the queries inside the filter now: a filter may send one of its own */
        $open = [];
        $ours = null;
        $enter = static function (mixed $query) use (&$open, &$ours): mixed {
            $isOurs = $ours === null && $open === [] && is_string($query) && preg_match(self::WRITE, $query) === 1;
            if ($isOurs) {
                $ours = false;
            }
            $open[] = $isOurs;

            return $query;
        };
        $leave = function (mixed $query) use (&$open, &$ours, $modes, $maria): mixed {
            if (array_pop($open) !== true || !is_string($query) || preg_match(self::WRITE, $query, $match) !== 1 || !$this->isWhole($query)) {
                return $query;
            }

            $ours = strtoupper($match[2]);

            return $maria
                // MariaDB reads the text of the statement by this mode, a backslash included, so it is the one of the session at that moment.
                ? "SET STATEMENT sql_mode=CONCAT(@@SESSION.sql_mode,',STRICT_ALL_TABLES') FOR {$query}"
                // An optimizer hint is read only right after the verb, and only the first comment of hints.
                : "{$match[1]}{$match[2]} /*+ SET_VAR(sql_mode='{$modes}')" . (isset($match[3]) ? '' : ' */') . substr($query, strlen($match[0]));
        };

        HookSupport::addFilter('query', $enter, PHP_INT_MIN);
        HookSupport::addFilter('query', $leave, PHP_INT_MAX);

        try {
            $result = $write();
        } finally {
            HookSupport::removeFilter('query', $enter, PHP_INT_MIN);
            HookSupport::removeFilter('query', $leave, PHP_INT_MAX);
        }

        if ($maria && is_string($ours)) {
            $this->tellCounts($ours, $result !== false);

            if ($result === true) {
                // HyperDB counts only after a verb that it knows.
                return $this->wpdb->rows_affected;
            }
        }

        return $result;
    }

    /**
     * Whether this `$wpdb` sends each statement to the server of its table, by what
     * its class can do: the two drop-ins say which table is where by `add_table()`.
     * MariaDB is not asked, because WordPress finds the table after `SET STATEMENT`.
     */
    private function routesByTable(): bool
    {
        return method_exists($this->wpdb, 'add_table');
    }

    /**
     * The modes of this session of MySQL and the strict one, or null when the
     * session is strict already. Read once for each session: WordPress sets them
     * when it connects, and MySQL reads the text by the mode of the session,
     * whatever the hint says.
     */
    private function strictModes(mysqli $connection): ?string
    {
        $session = $connection->thread_id;

        if (!isset($this->modes[$session])) {
            try {
                $answer = $connection->query('SELECT @@SESSION.sql_mode');
            } catch (mysqli_sql_exception) {
                $answer = false;
            }

            $modes = $answer instanceof mysqli_result ? ($answer->fetch_row()[0] ?? null) : null;

            if (!is_string($modes) || preg_match('/^[A-Z0-9_,]*$/', $modes) !== 1) {
                // The server is gone, and `$wpdb` connects again when it writes.
                return 'STRICT_ALL_TABLES';
            }

            $this->modes[$session] = $modes;
        }

        $modes = $this->modes[$session];

        return preg_match('/\bSTRICT_(?:ALL|TRANS)_TABLES\b/', $modes) === 1 ? null : rtrim("STRICT_ALL_TABLES,{$modes}", ',');
    }

    /**
     * Does here the check of the characters that `wpdb::query()` does after the
     * filter, because it finds the table only in a statement with no hint. When
     * the check fails the statement goes as it is, and wpdb refuses it.
     */
    private function isWhole(string $query): bool
    {
        if (preg_match('/[^\x00-\x7F]/', $query) !== 1) {
            return true;
        }

        $check = Closure::bind(function () use ($query): bool {
            /** @var wpdb $this */
            // @phpstan-ignore property.protected, method.protected (bound to wpdb)
            if ($this->check_current_query && $this->strip_invalid_text_from_query($query) !== $query) {
                return false;
            }

            // @phpstan-ignore property.protected (bound to wpdb)
            $this->check_current_query = false;

            return true;
        }, $this->wpdb, wpdb::class);

        return $check();
    }

    /** wpdb reads the count and the id only of a statement that starts with the verb. */
    private function tellCounts(string $verb, bool $done): void
    {
        $connection = Closure::bind(static fn (wpdb $wpdb): mixed => $wpdb->dbh ?? null, null, wpdb::class)($this->wpdb);

        if (!$connection instanceof mysqli) {
            return;
        }

        if ($done) {
            $this->wpdb->rows_affected = (int) $connection->affected_rows;
        }

        if ($verb !== 'UPDATE') {
            $this->wpdb->insert_id = $done ? (int) $connection->insert_id : 0;
        }
    }
}
