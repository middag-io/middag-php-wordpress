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

use Middag\WordPress\Tests\Runtime\Fixture\ModuleSets\RecordingModule;

/**
 * A module left out because it depends on the disabled DeltaModule: its
 * hook class never registers.
 *
 * @internal
 */
final class EpsilonModule extends RecordingModule
{
    protected const MODULE_IDNUMBER = 'epsilon';

    protected const REQUIRES = ['delta'];

    protected const HOOKS = [EpsilonHooks::class];
}
