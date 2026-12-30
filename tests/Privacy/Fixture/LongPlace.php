<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Privacy\Fixture;

use Middag\Framework\Privacy\Contract\ResumablePlaceInterface;
use Middag\Framework\Privacy\ErasurePart;
use Middag\Framework\Privacy\ExportPart;
use Middag\Framework\Privacy\PlaceErasure;
use Middag\WordPress\Tests\Integration\Privacy\Fixture\Places\KeptReason;

/**
 * A place that needs two parts, and has nothing to show in the first.
 *
 * @internal
 */
final class LongPlace implements ResumablePlaceInterface
{
    public static function name(): string
    {
        return 'shop.long';
    }

    public function export(int|string $person): iterable
    {
        return [['number' => 1]];
    }

    public function erase(int|string $person): PlaceErasure
    {
        return PlaceErasure::of(erased: 1)->withKept(KeptReason::TaxLaw, 3);
    }

    public function exportPart(int|string $person, ?string $after = null): ExportPart
    {
        return $after === 'half' ? new ExportPart([['number' => 1]]) : new ExportPart([], 'half');
    }

    public function erasePart(int|string $person, ?string $after = null): ErasurePart
    {
        return $after === 'half'
            ? new ErasurePart(PlaceErasure::of()->withKept(KeptReason::TaxLaw, 1))
            : new ErasurePart(PlaceErasure::of(erased: 1)->withKept(KeptReason::TaxLaw, 2), 'half');
    }
}
