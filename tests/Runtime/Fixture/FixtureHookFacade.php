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

use Middag\Framework\Kernel\Facade\HookFacade;

/**
 * Hook facade of the Fixture fixture product, in its facade slot.
 *
 * @internal
 */
final class FixtureHookFacade extends HookFacade
{
    protected static function facadeSlot(): string
    {
        return FixtureFacade::class;
    }
}
