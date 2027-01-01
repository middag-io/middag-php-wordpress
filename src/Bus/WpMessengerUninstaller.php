<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Bus;

use LogicException;
use Middag\WordPress\Database\DdlGuard;
use Middag\WordPress\Exception\WordPressConfigurationException;
use Middag\WordPress\Support\ActionSchedulerSupport;
use wpdb;

/**
 * The messenger cleanup of an uninstall (WP-010, rule 21), with no container.
 * It touches only what the component owns: the pending actions of its Action
 * Scheduler group, the WP-Cron events of its messenger hook and of its
 * recurring hooks, its parked and recurring options, and its failure table.
 * Another plugin's group, hooks, options and tables are left alone.
 *
 * @internal
 */
final class WpMessengerUninstaller
{
    /**
     * @throws WordPressConfigurationException when the failure table is not a failure table name ({@see WpFailureTable::PATTERN}); nothing is removed then
     */
    public static function uninstall(string $component, ?string $failureTable, string $tablePrefix = ''): void
    {
        if ($failureTable !== null) {
            WpFailureTable::assertName($failureTable);
        }

        ActionSchedulerSupport::unscheduleAll('', $component);

        $messengerHook = WpMessengerHooks::hookFor($component);

        foreach (_get_cron_array() as $hooks) {
            foreach (array_keys($hooks) as $hook) {
                $hook = (string) $hook;

                if ($hook === $messengerHook || WpRecurringScheduler::isRecurringHook($component, $hook)) {
                    wp_unschedule_hook($hook);
                }
            }
        }

        delete_option($component . WpRecurringScheduler::STATE_SUFFIX);
        delete_option($component . WpRedelivery::PARKED_OPTION_SUFFIX);
        WpRecurringTurnStore::clear($component);

        if ($failureTable === null) {
            return;
        }

        $wpdb = $GLOBALS['wpdb'] ?? null;

        if (!$wpdb instanceof wpdb) {
            throw new LogicException('The messenger uninstall needs the global $wpdb.');
        }

        DdlGuard::look($wpdb, $tablePrefix, sprintf('The removal of the table %s', WpFailureTable::name($wpdb, $failureTable)));
        $wpdb->query('DROP TABLE IF EXISTS ' . WpFailureTable::name($wpdb, $failureTable));
    }
}
