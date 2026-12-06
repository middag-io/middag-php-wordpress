<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Runtime\Fixture\ModuleSets\Owned\Eta;

use Middag\WordPress\Tests\Runtime\Fixture\ModuleSets\RecordingModule;

/**
 * An enabled module next to the disabled ZetaModule: it runs, and so does
 * its hook class.
 *
 * @internal
 */
final class EtaModule extends RecordingModule
{
    protected const MODULE_IDNUMBER = 'eta';

    protected const REQUIRES = [];

    protected const HOOKS = [EtaHooks::class];
}
