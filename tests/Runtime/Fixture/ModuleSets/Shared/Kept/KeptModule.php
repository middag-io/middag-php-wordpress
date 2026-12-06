<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Runtime\Fixture\ModuleSets\Shared\Kept;

use Middag\WordPress\Tests\Runtime\Fixture\ModuleSets\RecordingModule;
use Middag\WordPress\Tests\Runtime\Fixture\ModuleSets\Shared\Dropped\SharedHooks;

/**
 * An enabled module that lists a hook class living in the namespace of the
 * disabled DroppedModule, which lists it too.
 *
 * @internal
 */
final class KeptModule extends RecordingModule
{
    protected const MODULE_IDNUMBER = 'kept';

    protected const REQUIRES = [];

    protected const HOOKS = [SharedHooks::class];
}
