<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Cron;

use Middag\WordPress\Cron\CronEventMemory;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * WP-010, rule 33: the uninstall removes the events of the plugin's
 * registrars, with no container, and nothing of another plugin.
 *
 * @internal
 */
final class CronEventMemoryTest extends TestCase
{
    protected function setUp(): void
    {
        require_once __DIR__ . '/../stubs/wp-schema-stubs.php';
        $GLOBALS['__wp_test_unscheduled_hooks'] = [];
        $GLOBALS['__wp_test_options'] = ['acme_cron_events' => ['sync_orders' => 'hourly'], 'acme_shop_cron_events' => ['shop_sync' => 'hourly']];
        $GLOBALS['__wp_test_cron'] = [
            100 => [
                // Remembered, and moved on the site to a recurrence of WordPress.
                'sync_orders' => ['k' => ['schedule' => 'weekly', 'args' => []]],
                // Not in the option, which was lost once.
                'old_cleanup' => ['k' => ['schedule' => 'acme_daily_morning', 'args' => []]],
                'shop_sync' => ['k' => ['schedule' => 'acme_shop_hourly', 'args' => []]],
                'wp_version_check' => ['k' => ['schedule' => 'twicedaily', 'args' => []]],
                'one_shot' => ['k' => ['schedule' => false, 'args' => []]],
            ],
        ];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__wp_test_unscheduled_hooks'], $GLOBALS['__wp_test_options'], $GLOBALS['__wp_test_cron']);
    }

    #[Test]
    public function theUninstallRemovesTheEventsOfTheComponentOnly(): void
    {
        (new CronEventMemory('acme'))->removeEvents();

        self::assertSame(['shop_sync', 'wp_version_check', 'one_shot'], array_keys($GLOBALS['__wp_test_cron'][100]));
        self::assertSame(['acme_shop_cron_events'], array_keys($GLOBALS['__wp_test_options']));
    }

    #[Test]
    public function aStoredValueThatIsNotAnEventListIsReadAsEmpty(): void
    {
        $GLOBALS['__wp_test_options']['acme_cron_events'] = 'broken';

        self::assertSame([], (new CronEventMemory('acme'))->all());
    }
}
