<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Runtime\Fixture\ModuleSets\Missing;

use Middag\WordPress\Tests\Runtime\Fixture\ModuleSets\RecordingModule;

/**
 * @internal
 */
final class LonelyModule extends RecordingModule
{
    protected const MODULE_IDNUMBER = 'lonely';

    protected const REQUIRES = ['absent'];
}
