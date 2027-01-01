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
use Middag\WordPress\Exception\WordPressDatabaseException;
use Middag\WordPress\Logging\LoggerWithoutContainer;
use mysqli;
use wpdb;

/**
 * Asks the server whether a transaction is open on the connection, whoever
 * opened it: WordPress and any plugin may send `START TRANSACTION` or `SET
 * autocommit = 0` straight through `$wpdb`, and nothing keeps that anywhere.
 *
 * @internal
 */
final readonly class ServerTransaction
{
    /** Set on `$wpdb` once the warning about `autocommit` was given in the request. */
    private const string TOLD = 'middaglib_autocommit_told';

    /** What `$wpdb` says of the last statement, which the code around may still read. */
    private const array OF_THE_LAST = ['last_error', 'last_query', 'last_result', 'num_rows', 'rows_affected', 'func_call'];

    /** ER_SP_DOES_NOT_EXIST: the savepoint is gone at once, as every statement is a transaction of its own. */
    private const int NO_SAVEPOINT = 1305;

    /**
     * A savepoint lives only while a transaction is open, and with `autocommit`
     * off one always is. The two statements change nothing, and a drop-in that
     * splits reads and writes sends them to the primary.
     *
     * The answer that none is open is an error for `$wpdb`, and it is none: nothing
     * of it stays, and what the last statement of the other code left does.
     *
     * @throws WordPressDatabaseException when the server gave another answer
     */
    public static function isOpen(wpdb $wpdb): bool
    {
        $name = 'middaglib_ask_' . bin2hex(random_bytes(4));
        $last = self::last($wpdb);
        $suppressed = $wpdb->suppress_errors(true);

        try {
            if ($wpdb->query('SAVEPOINT ' . $name) !== false) {
                if ($wpdb->query('RELEASE SAVEPOINT ' . $name) !== false) {
                    self::putBack($wpdb, $last);

                    return true;
                }

                if (self::saysThatNoneIsThere($wpdb)) {
                    self::putBack($wpdb, $last);
                    self::dropTheErrorOf($name);

                    return false;
                }
            }

            throw new WordPressDatabaseException('The database did not say whether a transaction is open, so nothing was sent.', 0, WpDatabaseError::cause($wpdb));
        } finally {
            $wpdb->suppress_errors($suppressed);
        }
    }

    /**
     * Whether `autocommit` is off: who turned it off sends the `COMMIT`, or
     * nobody does. The log says so, in one line for each request, however many
     * plugins are in it. A drop-in that reads it from a replica answers that it
     * is on, which refuses more and never less.
     */
    public static function waitsForACommit(wpdb $wpdb): bool
    {
        $last = self::last($wpdb);
        $autocommit = (string) $wpdb->get_var('SELECT @@autocommit');
        self::putBack($wpdb, $last);

        if ($autocommit !== '0') {
            return false;
        }

        if (($wpdb->{self::TOLD} ?? false) === true) {
            return true;
        }

        // @phpstan-ignore property.notFound (wpdb is #[AllowDynamicProperties]: the mark lives on the connection)
        $wpdb->{self::TOLD} = true;
        LoggerWithoutContainer::create()->warning('Other code turned autocommit off on the connection of WordPress (SET autocommit = 0). What the plugins save now stays only if that code sends COMMIT, and a change of the tables saves what it has open.');

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    private static function last(wpdb $wpdb): array
    {
        return array_intersect_key(get_object_vars($wpdb), array_flip(self::OF_THE_LAST));
    }

    /**
     * @param array<string, mixed> $last
     */
    private static function putBack(wpdb $wpdb, array $last): void
    {
        foreach ($last as $name => $value) {
            $wpdb->{$name} = $value;
        }
    }

    /**
     * WordPress keeps each error of the request in a list, also the ones that are not
     * shown, and a tool that reads it lists them as errors of the page.
     */
    private static function dropTheErrorOf(string $savepoint): void
    {
        global $EZSQL_ERROR;

        if (\is_array($EZSQL_ERROR)) {
            $EZSQL_ERROR = array_values(array_filter($EZSQL_ERROR, static fn (mixed $error): bool => !\is_array($error) || !str_contains((string) ($error['query'] ?? ''), $savepoint)));
        }
    }

    private static function saysThatNoneIsThere(wpdb $wpdb): bool
    {
        $read = Closure::bind(static fn (wpdb $wpdb): mixed => $wpdb->dbh ?? null, null, wpdb::class);
        $handle = $read instanceof Closure ? $read($wpdb) : null;

        if ($handle instanceof mysqli) {
            try {
                return mysqli_errno($handle) === self::NO_SAVEPOINT;
            } catch (Error) {
                return false;
            }
        }

        // A drop-in with no mysqli: the English text of the server.
        return preg_match('/^SAVEPOINT \S+ does not exist$/', $wpdb->last_error) === 1;
    }
}
