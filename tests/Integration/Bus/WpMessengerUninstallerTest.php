<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Bus;

use Middag\WordPress\Bus\WpFailureTable;
use Middag\WordPress\Bus\WpMessengerHooks;
use Middag\WordPress\Bus\WpMessengerUninstaller;
use Middag\WordPress\Bus\WpRecurringScheduler;
use Middag\WordPress\Bus\WpRecurringTurnStore;
use Middag\WordPress\Bus\WpRedelivery;
use Middag\WordPress\Exception\KernelBootException;
use Middag\WordPress\Exception\WordPressConfigurationException;
use Middag\WordPress\Tests\Integration\Bus\Fixture\QueueFixtureKernel;
use PHPUnit\Framework\Attributes\Test;

/**
 * WP-010, rule 21: the uninstall removes the plugin's own actions, events,
 * options and failure table with no container, and nothing of another
 * plugin, another group or a component whose name starts the same way.
 *
 * @internal
 */
final class WpMessengerUninstallerTest extends MessengerIntegrationTestCase
{
    /** Components whose names could be mistaken for the plugin's. */
    private const array OTHERS = ['globex', 'queue_it_x', 'queue_it_recurring'];

    protected function tearDown(): void
    {
        foreach (self::OTHERS as $other) {
            self::resetQueue($other);
            delete_option($other . WpRecurringScheduler::STATE_SUFFIX);
            delete_option($other . WpRedelivery::PARKED_OPTION_SUFFIX);
            WpRecurringTurnStore::clear($other);
            $GLOBALS['wpdb']->query('DROP TABLE IF EXISTS ' . $GLOBALS['wpdb']->prefix . $other . '_messenger_failures');
        }

        parent::tearDown();
    }

    #[Test]
    public function uninstallCleansEverything(): void
    {
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        foreach ([self::GROUP, ...self::OTHERS] as $component) {
            as_enqueue_async_action(WpMessengerHooks::hookFor($component), [['id' => $component]], $component);
            as_schedule_cron_action(time(), '0 3 * * *', $component . WpRecurringScheduler::INFIX . 'abcdef12', ['f'], $component);
            wp_schedule_single_event(time() + 60, WpMessengerHooks::hookFor($component), [['id' => $component . '-cron']]);
            wp_schedule_event(time() + 60, 'hourly', $component . WpRecurringScheduler::INFIX . '0a1b2c3d', ['f']);
            wp_schedule_event(time() + 60, 'hourly', $component . WpRecurringScheduler::INFIX . WpRecurringScheduler::RECONCILE);
            update_option($component . WpRecurringScheduler::STATE_SUFFIX, ['fingerprint' => 'f', 'hooks' => []]);
            update_option($component . WpRedelivery::PARKED_OPTION_SUFFIX, [['timestamp' => 1, 'args' => []]]);
            self::assertTrue((new WpRecurringTurnStore($component))->swap('abcdef12', null, 'held'));
            dbDelta(WpFailureTable::createSql($GLOBALS['wpdb'], $component . '_messenger_failures'));
        }

        // Another group on the plugin's own hook name is another plugin's.
        as_enqueue_async_action(WpMessengerHooks::hookFor(self::GROUP), [['id' => 'foreign']], 'globex');

        QueueFixtureKernel::uninstall();

        self::assertSame([], self::actions('pending', self::GROUP), 'the plugin group is cancelled');
        self::assertSame([], self::cronEvents(WpMessengerHooks::hookFor(self::GROUP)));
        self::assertSame([], self::cronEvents(self::GROUP . '_recurring_0a1b2c3d'));
        self::assertSame([], self::cronEvents(self::GROUP . '_recurring_reconcile'));
        self::assertFalse(get_option(self::GROUP . WpRecurringScheduler::STATE_SUFFIX));
        self::assertFalse(get_option(self::GROUP . WpRedelivery::PARKED_OPTION_SUFFIX));
        self::assertNull((new WpRecurringTurnStore(self::GROUP))->get('abcdef12'));
        self::assertNull($GLOBALS['wpdb']->get_var("SHOW TABLES LIKE '" . $GLOBALS['wpdb']->prefix . QueueFixtureKernel::FAILURE_TABLE . "'"));

        foreach (self::OTHERS as $other) {
            self::assertCount($other === 'globex' ? 3 : 2, self::actions('pending', $other), $other . ' keeps its actions');
            self::assertCount(1, self::cronEvents(WpMessengerHooks::hookFor($other)), $other);
            self::assertCount(1, self::cronEvents($other . '_recurring_0a1b2c3d'), $other);
            self::assertCount(1, self::cronEvents($other . '_recurring_reconcile'), $other);
            self::assertNotFalse(get_option($other . WpRecurringScheduler::STATE_SUFFIX), $other);
            self::assertNotFalse(get_option($other . WpRedelivery::PARKED_OPTION_SUFFIX), $other);
            self::assertSame('held', (new WpRecurringTurnStore($other))->get('abcdef12'), $other);
            $table = $GLOBALS['wpdb']->prefix . $other . '_messenger_failures';
            self::assertSame($table, $GLOBALS['wpdb']->get_var($GLOBALS['wpdb']->prepare('SHOW TABLES LIKE %s', $GLOBALS['wpdb']->esc_like($table))), $other . ' keeps its table');
        }

        // A plugin with no uninstall entry never boots on uninstall.
        try {
            QueueFixtureKernel::container();
            self::fail('The uninstall needs no container.');
        } catch (KernelBootException) {
            $this->addToAssertionCount(1);
        }
    }

    #[Test]
    public function uninstallNeverDropsAWordPressTable(): void
    {
        $wpdb = $GLOBALS['wpdb'];
        $tables = array_values($wpdb->tables('all', false));
        self::assertContains('options', $tables);

        foreach ($tables as $table) {
            try {
                WpMessengerUninstaller::uninstall(self::GROUP, (string) $table);
                self::fail('The uninstall must refuse the WordPress table ' . $table);
            } catch (WordPressConfigurationException) {
                $this->addToAssertionCount(1);
            }
        }

        foreach ($wpdb->tables('blog') as $physical) {
            self::assertSame($physical, $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($physical))), $physical . ' is still there');
        }

        self::assertNotFalse(get_option('siteurl'));
    }
}
