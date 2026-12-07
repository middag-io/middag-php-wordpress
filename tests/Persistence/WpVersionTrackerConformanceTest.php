<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Persistence;

use Middag\Framework\Database\Conformance\VersionTrackerConformanceTestCase;
use Middag\Framework\Database\Contract\VersionTrackerInterface;
use Middag\WordPress\Persistence\VersionTracker;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * The version tracker kit (FW-024) over the option of `VersionTracker`
 * (WP-006 row 7, WP-012 rule 43): every instance of one test reads the same
 * option, each test its own.
 *
 * @internal
 */
#[CoversClass(VersionTracker::class)]
final class WpVersionTrackerConformanceTest extends VersionTrackerConformanceTestCase
{
    private string $option = '';

    protected function tearDown(): void
    {
        unset($GLOBALS['__wp_test_options'], $GLOBALS['__wp_test_option_autoload']);
    }

    protected function createTracker(): VersionTrackerInterface
    {
        if ($this->option === '') {
            $this->option = 'acme_kit_' . bin2hex(random_bytes(4)) . '_schema_version';
        }

        return new VersionTracker($this->option);
    }
}
