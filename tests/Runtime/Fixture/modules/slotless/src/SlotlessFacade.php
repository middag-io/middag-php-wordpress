<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Fixture\Slotless;

use Middag\Framework\Kernel\Facade\AbstractFacade;

/**
 * A facade that extends the framework base directly: it resolves through the
 * default slot, which a product must never use.
 */
final class SlotlessFacade extends AbstractFacade
{
    public static function getFacadeAccessor(): string
    {
        return SlotlessService::class;
    }
}
