<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Cases\Host;

use Middag\WordPress\Runtime\WpKernel;
use Throwable;
use WP_Hook;
use WP_Textdomain_Registry;
use wpdb;

/** The WordPress of this process: each case turns a plugin on in it, and leaves nothing behind. */
final class Site
{
    /** @var null|array<string, WP_Hook> the hooks of WordPress with no plugin of a case */
    private static ?array $hooks = null;

    /** The connection of this process: a set may put others in its place. */
    private static ?wpdb $connection = null;

    /** The address of the site: a set may give it another. */
    private static ?string $address = null;

    /** @param class-string<CaseKernel> $kernel */
    public static function start(Plugin $plugin, string $kernel = CaseKernel::class): void
    {
        self::$hooks ??= self::hooks();
        CaseKernel::$plugins[$kernel] = $plugin;
        $kernel::init();
        $kernel::container();
    }

    /** What a new request starts with: the hooks of WordPress, and no plugin. The database stays. */
    public static function forget(): void
    {
        self::$hooks ??= self::hooks();
        WpKernel::resetAll();
        $GLOBALS['wp_filter'] = self::$hooks;
        self::$hooks = self::hooks();
        wp_set_current_user(0);
        wp_cache_flush();
    }

    /** Takes out of the database what the plugin of a case wrote. */
    public static function clean(string $name = 'proof'): void
    {
        $GLOBALS['wpdb'] = self::$connection ??= $GLOBALS['wpdb'];
        // The mailer of WordPress keeps the server of the message before.
        unset($GLOBALS['phpmailer']);
        self::forget();
        self::$address ??= get_option('home');
        update_option('home', self::$address);
        update_option('siteurl', self::$address);
        $prefix = str_replace('-', '_', $name);
        $database = self::database();

        foreach ($database->get_col("SHOW TABLES LIKE '{$database->prefix}{$prefix}\\_%'") as $table) {
            $database->query("DROP TABLE `{$table}`");
        }

        $database->query("DELETE FROM {$database->options} WHERE option_name LIKE '%{$prefix}%' OR option_name = 'cron'");

        // What WordPress asked of wordpress.org about its own versions.
        delete_site_transient('update_core');
        unload_textdomain($name);
        unset($GLOBALS['l10n_unloaded'][$name]);
        $GLOBALS['wp_textdomain_registry'] = new WP_Textdomain_Registry();

        while (restore_previous_locale() !== false);

        foreach (['actions', 'claims', 'logs', 'groups'] as $table) {
            $database->query("DELETE FROM {$database->prefix}actionscheduler_{$table}");
        }

        wp_cache_flush();
    }

    public static function database(): wpdb
    {
        return $GLOBALS['wpdb'];
    }

    /** The cause of a start that did not happen. */
    public static function cause(Throwable $throwable): Throwable
    {
        return $throwable->getPrevious() ?? $throwable;
    }

    /** @return array<string, WP_Hook> */
    private static function hooks(): array
    {
        return array_map(static fn (WP_Hook $hook): WP_Hook => clone $hook, $GLOBALS['wp_filter']);
    }
}
