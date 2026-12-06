<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Runtime\Fixture\ModuleSets\Shared\Dropped;

use Middag\WordPress\Tests\Runtime\Fixture\ModuleSets\RecordingModule;

/**
 * A disabled module in a namespace of its own that lists SharedHooks, which
 * the enabled KeptModule lists too.
 *
 * @internal
 */
final class DroppedModule extends RecordingModule
{
    protected const MODULE_IDNUMBER = 'dropped';

    protected const REQUIRES = [];

    protected const HOOKS = [SharedHooks::class];

    public function isEnabled(): bool
    {
        return false;
    }
}
