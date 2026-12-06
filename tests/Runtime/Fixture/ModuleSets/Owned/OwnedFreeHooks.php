<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Runtime\Fixture\ModuleSets\Owned;

use Middag\Framework\Kernel\Contract\HookManagerInterface;
use Middag\Framework\Kernel\Contract\HookRegisterInterface;
use Middag\WordPress\Tests\Runtime\Fixture\ModuleRecorder;

/**
 * A hook class no module owns: discovery registers it at boot step 6.
 *
 * @internal
 */
final class OwnedFreeHooks implements HookRegisterInterface
{
    public function register(HookManagerInterface $hooks): void
    {
        ModuleRecorder::$events[] = 'hooks:owned-free';
    }
}
