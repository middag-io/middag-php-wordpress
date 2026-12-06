<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Runtime\Fixture\Facade;

use Middag\WordPress\Tests\Fixture\Acme\Greeter;
use Middag\WordPress\Tests\Runtime\Fixture\AcmeFacade;

/**
 * A second facade of the Acme fixture product, in its slot, with the short
 * name of the module's `GreeterFacade`.
 *
 * @internal
 */
final class GreeterFacade extends AcmeFacade
{
    public static function getFacadeAccessor(): string
    {
        return Greeter::class;
    }
}
