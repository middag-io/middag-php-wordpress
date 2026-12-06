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
 * A module that is not enabled: its hook class never registers.
 *
 * @internal
 */
final class DeltaModule extends RecordingModule
{
    protected const MODULE_IDNUMBER = 'delta';

    protected const REQUIRES = [];

    protected const HOOKS = [DeltaHooks::class];

    public function isEnabled(): bool
    {
        return false;
    }
}
