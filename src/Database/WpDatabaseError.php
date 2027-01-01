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
use Middag\Framework\Database\Internal\DriverFailure;
use Middag\WordPress\Exception\WordPressDatabaseException;
use mysqli;
use PDOException;
use Throwable;
use wpdb;

/**
 * The error of the last statement of `$wpdb`, without the values of the rows.
 *
 * The text of a server can hold what somebody wrote, such as the repeated value
 * of a unique key or the text of a trigger. The log writes the causes of an
 * exception, so what the adapter gives keeps only a sentence that the framework
 * knows to have no value, with the names of the table, the column and the key.
 * Any other one becomes the number and the SQLSTATE. The sentences that WordPress
 * itself writes about the fields of a record stay, with the names of the fields.
 *
 * @internal
 */
final class WpDatabaseError
{
    /** What `$wpdb` says of a statement that it did not send. `%s` is a list of columns. */
    private const array OF_WORDPRESS = [
        'WordPress database error: Could not perform query because it contains invalid data.',
        'WordPress database error: Processing the value for the following field failed: %s. The supplied value may be too long or contains invalid data.',
        'WordPress database error: Processing the values for the following fields failed: %s. The supplied values may be too long or contain invalid data.',
        'Unable to retrieve the error message from the database server',
    ];

    /**
     * The numbers that say that the server does not answer this connection, or takes
     * no write at all, of MySQL, of MariaDB and of their client. Any other one is
     * about a statement.
     */
    private const array DOWN = [
        1040, // too many connections
        1053, // the server is shutting down
        1927, // the connection was killed (MariaDB)
        2002, 2003, // no connection to the server
        2006, 2013, 2055, // it went away
        4031, // the server closed it for its idle time (MySQL)
        1290, 1792, 1836, // it only reads
        1021, 1114, // the disk, or the place of the table, is full
    ];

    private function __construct() {}

    /**
     * Whether the last statement failed because the server does not answer, or takes
     * no write at all.
     * WordPress says nothing of a connection that it could not open again: it
     * keeps none.
     */
    public static function isDown(wpdb $wpdb): bool
    {
        if ($wpdb->last_error === '') {
            $own = Closure::bind(static fn (wpdb $wpdb): array => get_object_vars($wpdb), null, wpdb::class)($wpdb);

            return \array_key_exists('dbh', $own) && empty($own['dbh']);
        }

        return \in_array(self::ofServer($wpdb)[0], self::DOWN, true);
    }

    /**
     * The cause of an exception, or `$previous` when the database said nothing.
     */
    public static function cause(wpdb $wpdb, ?Throwable $previous = null): ?Throwable
    {
        return $wpdb->last_error === '' ? $previous : new WordPressDatabaseException(self::text($wpdb), self::ofServer($wpdb)[0], $previous);
    }

    /**
     * What is known of the last error, with no value of a row.
     */
    public static function text(wpdb $wpdb): string
    {
        [$number, $state] = self::ofServer($wpdb);

        if ($number === 0 && self::isOfWordPress($wpdb->last_error)) {
            return $wpdb->last_error;
        }

        $failure = new PDOException();
        $failure->errorInfo = [$state, $number, $wpdb->last_error];
        $known = DriverFailure::withoutValues($failure)->errorInfo[2] ?? null;

        return match (true) {
            $known !== null => $known,
            $number !== 0 => sprintf('The database refused it, with the error %d (SQLSTATE %s).', $number, $state),
            default => 'The database refused it.',
        };
    }

    /**
     * The number and the SQLSTATE of the error, when the server gave it to the
     * connection of `$wpdb`.
     *
     * @return array{int, string}
     */
    private static function ofServer(wpdb $wpdb): array
    {
        $connection = self::connection($wpdb);

        return $connection instanceof mysqli ? self::ofConnection($connection, $wpdb->last_error) : [0, ''];
    }

    private static function connection(wpdb $wpdb): mixed
    {
        return Closure::bind(static fn (wpdb $wpdb): mixed => $wpdb->dbh ?? null, null, wpdb::class)($wpdb);
    }

    /**
     * @return array{int, string}
     */
    private static function ofConnection(mysqli $connection, string $said): array
    {
        try {
            return mysqli_error($connection) === $said ? [mysqli_errno($connection), mysqli_sqlstate($connection)] : [0, ''];
        } catch (Error) {
            // A connection that is not open says nothing.
            return [0, ''];
        }
    }

    private static function isOfWordPress(string $said): bool
    {
        foreach (self::OF_WORDPRESS as $sentence) {
            // The text is in the language of the site.
            $told = \function_exists('__') ? __($sentence) : $sentence;

            if (preg_match('/^' . str_replace('%s', '[\w$, -]+', preg_quote($told, '/')) . '$/D', $said) === 1) {
                return true;
            }
        }

        return false;
    }
}
