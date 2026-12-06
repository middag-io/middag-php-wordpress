<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Runtime\Fixture\ModuleSets\Owned\Zeta;

use Middag\WordPress\Tests\Runtime\Fixture\ModuleSets\RecordingModule;
use Symfony\Component\DependencyInjection\Extension\ExtensionInterface;

/**
 * A module that is not enabled, in a namespace of its own: every class of
 * that namespace stays out of the compile, so ZetaHooks and ZetaExtraHooks,
 * which need the service only ZetaExtension defines, do not break the build.
 *
 * @internal
 */
final class ZetaModule extends RecordingModule
{
    protected const MODULE_IDNUMBER = 'zeta';

    protected const REQUIRES = [];

    protected const HOOKS = [ZetaHooks::class];

    public function getContainerExtension(): ExtensionInterface
    {
        return new ZetaExtension();
    }

    public function isEnabled(): bool
    {
        return false;
    }
}
