<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Database;

use Middag\WordPress\Database\WpDatabaseError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use wpdb;

/**
 * @internal
 */
final class WpDatabaseErrorTest extends TestCase
{
    #[Test]
    #[DataProvider('texts')]
    public function onlyWhatIsKnownToHaveNoValueStays(string $said, string $kept): void
    {
        self::assertSame($kept, WpDatabaseError::text($this->saying($said)));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function texts(): iterable
    {
        yield 'a repeated value' => ["Duplicate entry 'ada@example.org' for key 'wp_people.email'", "Duplicate entry for key 'wp_people.email'"];

        yield 'a value with quotes and lines' => ["Duplicate entry 'it''s 'me'\nand 'you' for key 'email'", "Duplicate entry for key 'email'"];

        yield 'a value of the wrong type' => ["Incorrect integer value: 'forty' for column 'age' at row 1", "Incorrect integer value for column 'age'"];

        yield 'a column left out' => ["Field 'name' doesn't have a default value", "Field 'name' doesn't have a default value"];

        yield 'a text that nobody knows' => ["Ada Lovelace can't order", 'The database refused it.'];

        yield 'a column that does not exist, which may be a value' => ["Unknown column 'ada' in 'field list'", 'The database refused it.'];

        yield 'what WordPress says of a field' => ['WordPress database error: Processing the value for the following field failed: name. The supplied value may be too long or contains invalid data.', 'WordPress database error: Processing the value for the following field failed: name. The supplied value may be too long or contains invalid data.'];

        yield 'the same sentence with a text that is no name of a column' => ['WordPress database error: Processing the value for the following field failed: ada@example.org. The supplied value may be too long or contains invalid data.', 'The database refused it.'];
    }

    #[Test]
    public function noCauseIsMadeOfNothing(): void
    {
        $previous = new RuntimeException();

        self::assertNull(WpDatabaseError::cause($this->saying('')));
        self::assertSame($previous, WpDatabaseError::cause($this->saying(''), $previous));
        self::assertSame($previous, WpDatabaseError::cause($this->saying('gone'), $previous)?->getPrevious());
    }

    private function saying(string $text): wpdb
    {
        $wpdb = new wpdb();
        $wpdb->last_error = $text;

        return $wpdb;
    }
}
