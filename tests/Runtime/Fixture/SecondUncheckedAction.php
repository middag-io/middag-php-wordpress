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

use Middag\Framework\Http\Attribute\Auth;

/**
 * A callback that asks for a login and names no capability.
 */
final class SecondUncheckedAction
{
    #[Auth]
    public function act(): void {}
}
