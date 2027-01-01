<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Runtime\Fixture\ModuleSets\Ordered;

use Middag\WordPress\Tests\Runtime\Fixture\ModuleSets\RecordingModule;
use Symfony\Component\DependencyInjection\Extension\ExtensionInterface;

/**
 * A module that is not enabled: its hook class never registers, and the
 * class stays out of the compile although it needs a service only this
 * module's extension defines.
 *
 * @internal
 */
final class DeltaModule extends RecordingModule
{
    protected const MODULE_IDNUMBER = 'delta';

    protected const REQUIRES = [];

    protected const HOOKS = [DeltaHooks::class];

    public function getContainerExtension(): ExtensionInterface
    {
        return new DeltaExtension();
    }

    public function whyDisabled(): string
    {
        return 'the shop has 0% of its settings';
    }

    public function isEnabled(): bool
    {
        return false;
    }
}
