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

use Middag\Framework\Kernel\Contract\HookManagerInterface;
use Middag\Framework\Kernel\Contract\HookRegisterInterface;

/**
 * A hook class outside every discovered module root: never registered.
 *
 * @internal
 */
final class StrayHooks implements HookRegisterInterface
{
    public function register(HookManagerInterface $hooks): void
    {
        BootRecorder::$events[] = 'stray-hooks';
    }
}
