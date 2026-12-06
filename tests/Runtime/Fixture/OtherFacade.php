<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Runtime\Fixture;

use Middag\Framework\Kernel\Facade\AbstractFacade;

/**
 * Facade base of the Other fixture product: its own facade slot.
 *
 * @internal
 */
abstract class OtherFacade extends AbstractFacade
{
    protected static function facadeSlot(): string
    {
        return self::class;
    }
}
