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

use Middag\Framework\Persistence\Model;
use Middag\Framework\Persistence\OwnsModelSlot;

/**
 * Model base of the Fixture fixture product: its own Model slot.
 *
 * @internal
 */
abstract class FixtureModel extends Model
{
    use OwnsModelSlot;
}
