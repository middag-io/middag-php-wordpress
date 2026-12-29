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

use Middag\WordPress\Exception\WordPressDatabaseException;
use Throwable;

/**
 * What the database said about a failure, without the values of the rows.
 *
 * The text of a server can hold what somebody wrote, such as the repeated value
 * of a unique key. The log writes the causes of an exception, so the cause that
 * the adapter gives keeps the number of the error and the names of the table, the
 * column and the key, and no value.
 *
 * @internal
 */
final class WpDatabaseError
{
    private const string HIDDEN = '[REDACTED]';

    private function __construct() {}

    /**
     * The cause of an exception, or `$previous` when the database said nothing.
     */
    public static function cause(string $text, int $number = 0, ?Throwable $previous = null): ?Throwable
    {
        return $text === '' ? $previous : new WordPressDatabaseException(self::withoutValues($text), $number, $previous);
    }

    /**
     * The text of MySQL or MariaDB with each value hidden. The names of a table,
     * a column or a key stay.
     */
    public static function withoutValues(string $text): string
    {
        foreach ([
            // `Duplicate entry 'abc' for key 'name'`, `Incorrect integer value: 'abc' for column 'age' at row 1`.
            '/(?<=Duplicate entry |value: |value )\'.*\'(?= for (?:key|column|function)\b)/s',
            '/(?<=value: )\'.*\'(?= at row \d)/s',
            // The piece of the statement beside an error of syntax.
            '/(?<=near )\'.*\'(?= at line \d)/s',
            // The same, where the server cut the text.
            '/(?<=Duplicate entry |value: |value |near )\'(?!.*\' (?:for|at) ).*$/s',
        ] as $shape) {
            $text = preg_replace($shape, self::HIDDEN, $text) ?? self::HIDDEN;
        }

        return $text;
    }
}
