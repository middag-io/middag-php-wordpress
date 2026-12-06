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

use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * An event dispatcher of a product: what the access listener must not be
 * registered on.
 *
 * @internal
 */
final class ProductEventDispatcher extends EventDispatcher
{
    public static function create(): EventDispatcher
    {
        return new EventDispatcher();
    }
}
