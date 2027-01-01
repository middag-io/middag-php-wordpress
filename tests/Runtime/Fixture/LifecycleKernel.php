<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Runtime\Fixture;

use Closure;
use Middag\WordPress\Database\WpdbConnectionAdapter;
use Middag\WordPress\Runtime\Contract\PluginUninstallInterface;
use Middag\WordPress\Runtime\WpPluginOptions;
use Middag\WordPress\Tests\Database\Schema\Fixtures\WidgetsSchema;
use RuntimeException;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Plugin whose activation and uninstall steps are recorded, with tables.
 *
 * @internal
 */
final class LifecycleKernel extends FixturePluginKernel
{
    /** @var list<string> */
    public static array $calls = [];

    /** @var list<string> each lifecycle callback with the site it ran on, as `activate@2` */
    public static array $sites = [];

    public static int $schemaVersion = 0;

    /** Whether onUninstall() purges the plugin's data, as a plugin with a purge setting does. */
    public static bool $purge = false;

    /** Whether the plugin lists a PluginUninstallInterface entry. */
    public static bool $withEntry = false;

    /** Whether the build throws, as a broken plugin's does. */
    public static bool $failBuild = false;

    /** Whether the plugin has the messenger failure table. */
    public static bool $withFailureTable = false;

    /** The site whose onActivate() throws, as a step that fails part-way; 0 for none. */
    public static int $throwOnSite = 0;

    /** The site whose onUninstall() throws; 0 for none. */
    public static int $throwOnUninstallOfSite = 0;

    /** What onUninstall() does besides, as a step of the plugin. */
    public static ?Closure $onUninstall = null;

    public static function reset(): void
    {
        self::$onUninstall = null;
        self::$calls = [];
        self::$sites = [];
        self::$schemaVersion = 0;
        self::$purge = false;
        self::$withEntry = false;
        self::$failBuild = false;
        self::$withFailureTable = false;
        self::$throwOnSite = 0;
        self::$throwOnUninstallOfSite = 0;
    }

    protected static function plugin(): WpPluginOptions
    {
        return new WpPluginOptions(
            pluginFile: self::PLUGIN_FILE,
            componentName: 'lifecycle',
            tablePrefix: 'lifecycle_',
            schemaVersion: self::$schemaVersion,
            failureTable: self::$withFailureTable,
        );
    }

    protected static function schemaClasses(): array
    {
        return [WidgetsSchema::class];
    }

    protected static function beforeSchemaUpgrade(int $fromVersion, int $toVersion, WpdbConnectionAdapter $connection): void
    {
        self::$calls[] = sprintf('beforeSchemaUpgrade %d>%d %s', $fromVersion, $toVersion, $connection->dialect()->table('notes'));
    }

    protected static function onActivate(): void
    {
        self::$calls[] = 'activate';
        self::$sites[] = 'activate@' . get_current_blog_id();

        if (self::$throwOnSite === get_current_blog_id()) {
            throw new RuntimeException('The activation failed on this site.');
        }
    }

    protected static function onDeactivate(): void
    {
        self::$sites[] = 'deactivate@' . get_current_blog_id();
    }

    protected static function onUninstall(): void
    {
        self::$calls[] = 'uninstall';
        // A step that starts the plugin writes this again.
        update_option('lifecycle_version_started', '1.0.0');
        self::$sites[] = 'uninstall@' . get_current_blog_id();

        if (self::$onUninstall instanceof Closure) {
            (self::$onUninstall)();
        }

        if (self::$purge) {
            delete_option('lifecycle_schema_version');
        }

        if (self::$throwOnUninstallOfSite === get_current_blog_id()) {
            throw new RuntimeException('The uninstall failed on this site.');
        }
    }

    protected static function hostEntries(): array
    {
        return self::$withEntry ? [PluginUninstallInterface::class] : [];
    }

    protected static function services(ContainerBuilder $builder): void
    {
        if (self::$failBuild) {
            throw new RuntimeException('The build failed.');
        }

        if (self::$withEntry) {
            $builder->register(PluginUninstallInterface::class, RecordingUninstall::class);
        }
    }
}
