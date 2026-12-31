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

    /** ER_SP_DOES_NOT_EXIST: the savepoint is gone at once, as every statement is a transaction of its own. */
    private const int NO_SAVEPOINT = 1305;

    /**
     * A savepoint lives only while a transaction is open, and with `autocommit`
     * off one always is. The two statements change nothing, and a drop-in that
     * splits reads and writes sends them to the primary.
     *
     * @throws WordPressDatabaseException when the server gave another answer
     */
    public static function isOpen(wpdb $wpdb): bool
    {
        $name = 'middaglib_ask_' . bin2hex(random_bytes(4));
        $suppressed = $wpdb->suppress_errors(true);

        try {
            if ($wpdb->query('SAVEPOINT ' . $name) !== false) {
                if ($wpdb->query('RELEASE SAVEPOINT ' . $name) !== false) {
                    return true;
                }

                if (self::saysThatNoneIsThere($wpdb)) {
                    // It is the answer, and not an error of who comes next.
                    $wpdb->last_error = '';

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
        if ((string) $wpdb->get_var('SELECT @@autocommit') !== '0') {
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
