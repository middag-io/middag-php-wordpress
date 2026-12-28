<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Privacy\Fixture\Places;

use Middag\Framework\Privacy\Contract\PersonalDataPlaceInterface;
use Middag\Framework\Privacy\PlaceErasure;

/**
 * Orders in memory, by the id of the account.
 *
 * @internal
 */
final class OrdersPlace implements PersonalDataPlaceInterface
{
    /** @var array<int, list<array<string, mixed>>> */
    public static array $orders = [];

    public static int $invoices = 0;

    public static function name(): string
    {
        return 'shop.orders';
    }

    public function export(int|string $person): iterable
    {
        yield from self::$orders[(int) $person] ?? [];
    }

    public function erase(int|string $person): PlaceErasure
    {
        $count = \count(self::$orders[(int) $person] ?? []);
        unset(self::$orders[(int) $person]);

        return PlaceErasure::of(erased: $count)->withKept(KeptReason::TaxLaw, self::$invoices);
    }
}
