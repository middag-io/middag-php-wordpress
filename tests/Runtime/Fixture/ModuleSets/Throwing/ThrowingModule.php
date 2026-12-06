<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Runtime\Fixture\ModuleSets\Throwing;

use Middag\WordPress\Support\HookSupport;
use Middag\WordPress\Tests\Runtime\Fixture\ModuleSets\RecordingModule;
use RuntimeException;

/**
 * A module that adds a hook, then fails in boot().
 *
 * @internal
 */
final class ThrowingModule extends RecordingModule
{
    protected const MODULE_IDNUMBER = 'throwing';

    public function boot(): void
    {
        parent::boot();
        HookSupport::addAction('init', [$this, 'onInit'], 11);

        throw new RuntimeException('the module failed to boot');
    }

    public function onInit(): void {}
}
