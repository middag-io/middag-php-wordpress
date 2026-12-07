<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Bus;

use Middag\WordPress\Exception\WordPressConfigurationException;

/**
 * Whether Action Scheduler is loaded, and the boot failure of a plugin that
 * needs it and does not ship it (WP-010, rule 30). The library suggests
 * `woocommerce/action-scheduler` and never requires it.
 *
 * @api
 */
final class ActionSchedulerRequirement
{
    public const string PACKAGE = 'woocommerce/action-scheduler';

    public static function isLoaded(): bool
    {
        return function_exists('as_enqueue_async_action') && class_exists('ActionScheduler', false);
    }

    /**
     * @param string $neededBy what needs the package, for example a command class
     *
     * @throws WordPressConfigurationException when the package is not loaded
     */
    public static function assert(string $neededBy): void
    {
        if (self::isLoaded()) {
            return;
        }

        throw new WordPressConfigurationException(sprintf(
            '%s needs Action Scheduler: install and activate the Action Scheduler plugin (or WooCommerce, which ships it) on the site, or require %s in the plugin and include its action-scheduler.php from the plugin main file before plugins_loaded.',
            $neededBy,
            self::PACKAGE,
        ));
    }
}
