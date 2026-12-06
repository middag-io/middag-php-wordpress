<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Fixture\Other;

use Middag\WordPress\Tests\Runtime\Fixture\OtherFacade;

/**
 * A facade of the Other fixture product, in its facade slot.
 *
 * @internal
 */
final class GreeterFacade extends OtherFacade
{
    public static function getFacadeAccessor(): string
    {
        return Greeter::class;
    }
}
