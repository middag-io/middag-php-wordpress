<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Runtime\Fixture\ModuleSets\Ordered;

use Middag\Framework\Kernel\Contract\HookManagerInterface;
use Middag\Framework\Kernel\Contract\HookRegisterInterface;
use Middag\WordPress\Tests\Runtime\Fixture\ModuleRecorder;

/**
 * A hook class no module lists: WpHookRegisters registers it after the modules.
 *
 * @internal
 */
final class FreeHooks implements HookRegisterInterface
{
    public function register(HookManagerInterface $hooks): void
    {
        ModuleRecorder::$events[] = 'hooks:free';
    }
}
