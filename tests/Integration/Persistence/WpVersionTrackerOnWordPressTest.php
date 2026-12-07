<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Persistence;

use Middag\Framework\Database\Conformance\VersionTrackerConformanceTestCase;
use Middag\Framework\Database\Contract\VersionTrackerInterface;
use Middag\WordPress\Persistence\VersionTracker;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * The version tracker kit (FW-024) on a real WordPress (WP-006 row 7,
 * WP-012 rule 43): the version is an option of the site, written
 * autoloaded, and every instance of one test reads the same option.
 *
 * @internal
 */
#[CoversClass(VersionTracker::class)]
final class WpVersionTrackerOnWordPressTest extends VersionTrackerConformanceTestCase
{
    private string $option = '';

    protected function tearDown(): void
    {
        if ($this->option === '') {
            return;
        }

        global $wpdb;
        $autoload = $wpdb->get_var($wpdb->prepare("SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", $this->option));
        delete_option($this->option);

        if ($autoload !== null) {
            self::assertContains($autoload, ['on', 'yes', 'auto-on'], 'The version option is not autoloaded.');
        }
    }

    protected function createTracker(): VersionTrackerInterface
    {
        if ($this->option === '') {
            $this->option = 'acme_kit_' . bin2hex(random_bytes(4)) . '_schema_version';
        }

        return new VersionTracker($this->option);
    }
}
