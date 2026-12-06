<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Admin;

use LogicException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Matcher\RequestMatcherInterface;

/**
 * The matcher a test gives the kernel's `RouterListener`: any call is a late
 * match, which the admin entry must never cause.
 *
 * @internal
 */
final class LateMatchTrap implements RequestMatcherInterface
{
    public static int $calls = 0;

    public function matchRequest(Request $request): array
    {
        ++self::$calls;

        throw new LogicException('The kernel matched an admin request again.');
    }
}
