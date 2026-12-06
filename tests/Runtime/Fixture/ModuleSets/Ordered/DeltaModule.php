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
 * @internal
 */
final class DeltaModule extends RecordingModule
{
    protected const MODULE_IDNUMBER = 'delta';

    protected const REQUIRES = [];

    public function isEnabled(): bool
    {
        return false;
    }
}
