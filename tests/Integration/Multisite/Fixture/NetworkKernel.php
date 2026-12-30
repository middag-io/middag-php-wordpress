<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Multisite\Fixture;

use Middag\Framework\Bus\DependencyInjection\MessengerOptions;
use Middag\Framework\Bus\DependencyInjection\TransportOptions;
use Middag\WordPress\Runtime\WpPluginOptions;
use Middag\WordPress\Tests\Runtime\Fixture\FixturePluginKernel;
use RuntimeException;

/**
 * A plugin on a real network: a schema table, the messenger failure table,
 * and lifecycle callbacks that record the site they ran on.
 *
 * @internal
 */
final class NetworkKernel extends FixturePluginKernel
{
    public const string COMPONENT = 'netk';

    /** @var list<string> each lifecycle callback with the site it ran on, as `activate@2` */
    public static array $sites = [];

    /** Whether onActivate() throws, as a plugin whose activation aborts. */
    public static bool $throw = false;

    /** The site whose onActivate() throws; 0 for none. */
    public static int $throwOnSite = 0;

    /** Whether the uninstall takes the data of the plugin too. */
    public static bool $dropTables = false;

    protected static function plugin(): WpPluginOptions
    {
        return new WpPluginOptions(
            pluginFile: self::PLUGIN_FILE,
            componentName: self::COMPONENT,
            tablePrefix: 'netk_',
            schemaVersion: 1,
            failureTable: true,
        );
    }

    protected static function messengerOptions(): MessengerOptions
    {
        return new MessengerOptions(
            transports: [
                'async' => new TransportOptions('wp-action-scheduler://default'),
                'failed' => new TransportOptions('wp-failure://default?table=netk_messenger_failures'),
            ],
            failureTransport: 'failed',
        );
    }

    protected static function schemaClasses(): array
    {
        return [NotesSchema::class];
    }

    protected static function onActivate(): void
    {
        self::$sites[] = 'activate@' . get_current_blog_id();

        if (self::$throw || self::$throwOnSite === get_current_blog_id()) {
            throw new RuntimeException('The activation of the plugin failed.');
        }
    }

    protected static function onDeactivate(): void
    {
        self::$sites[] = 'deactivate@' . get_current_blog_id();
    }

    protected static function onUninstall(): void
    {
        self::$sites[] = 'uninstall@' . get_current_blog_id();

        if (self::$dropTables) {
            $GLOBALS['wpdb']->query('DROP TABLE ' . $GLOBALS['wpdb']->prefix . 'netk_notes');
        }
    }
}
