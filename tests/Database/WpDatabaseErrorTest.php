<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Database;

use Middag\WordPress\Database\WpDatabaseError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
final class WpDatabaseErrorTest extends TestCase
{
    #[Test]
    #[DataProvider('texts')]
    public function theValueIsHiddenAndTheNamesStay(string $said, string $kept): void
    {
        self::assertSame($kept, WpDatabaseError::withoutValues($said));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function texts(): iterable
    {
        yield 'a repeated value' => ["Duplicate entry 'ada@example.org' for key 'wp_people.email'", "Duplicate entry [REDACTED] for key 'wp_people.email'"];

        yield 'a value with quotes and lines' => ["Duplicate entry 'it''s 'me'\nand 'you' for key 'email'", "Duplicate entry [REDACTED] for key 'email'"];

        yield 'a value of the wrong type' => ["Incorrect integer value: 'forty' for column 'age' at row 1", "Incorrect integer value: [REDACTED] for column 'age' at row 1"];

        yield 'a truncated number' => ["Truncated incorrect DOUBLE value: 'forty'", 'Truncated incorrect DOUBLE value: [REDACTED]'];

        yield 'a piece of the statement' => ["You have an error in your SQL syntax; check the manual for the right syntax to use near 'ada' WHERE' at line 1", 'You have an error in your SQL syntax; check the manual for the right syntax to use near [REDACTED] at line 1'];

        yield 'a text that was cut' => ["Duplicate entry 'ada@exam", 'Duplicate entry [REDACTED]'];

        yield 'no value' => ["Unknown column 'nope' in 'field list'", "Unknown column 'nope' in 'field list'"];
    }

    #[Test]
    public function theCauseHasTheNumberAndNoCauseIsMadeOfNothing(): void
    {
        self::assertSame(1054, WpDatabaseError::cause("Unknown column 'x'", 1054)?->getCode());
        self::assertNull(WpDatabaseError::cause('', 1054));
    }
}
