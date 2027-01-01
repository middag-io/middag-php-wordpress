<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Privacy\Fixture\Places;

use Middag\Framework\Privacy\Contract\PersonalDataPlaceInterface;
use Middag\Framework\Privacy\PlaceErasure;
use RuntimeException;

/**
 * A place that fails when the test says so.
 *
 * @internal
 */
final class NotesPlace implements PersonalDataPlaceInterface
{
    public static bool $fails = false;

    /** @var list<array<string, mixed>> */
    public static array $notes = [];

    /** What the erasure answers, when the test says it. */
    public static ?PlaceErasure $erasure = null;

    public static function name(): string
    {
        return 'shop.notes';
    }

    public function export(int|string $person): iterable
    {
        yield from self::$notes;

        self::fail();
    }

    public function erase(int|string $person): PlaceErasure
    {
        self::fail();

        return self::$erasure ?? PlaceErasure::nothing();
    }

    private static function fail(): void
    {
        if (self::$fails) {
            throw new RuntimeException('The notes of jane@example.org are locked.');
        }
    }
}
