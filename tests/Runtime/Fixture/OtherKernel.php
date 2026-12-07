<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Runtime\Fixture;

use Middag\Framework\Kernel\Contract\ComponentNameResolverInterface;
use Middag\Framework\Kernel\Contract\HostEventBridgeInterface;
use Middag\WordPress\Runtime\WpPluginOptions;
use stdClass;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Second plugin of the two-plugin fixtures.
 *
 * @internal
 */
final class OtherKernel extends FixturePluginKernel
{
    /** The plugin file of the plugin's own plugin directory, used when {@see $ownPlugin} is set. */
    public const string OWN_PLUGIN_FILE = __DIR__ . '/plugins/other/other.php';

    /** Whether the plugin boots from its own plugin directory, with a computable library fingerprint. */
    public static bool $ownPlugin = false;

    /** The container dump directory, or null for the default. */
    public static ?string $directory = null;

    protected static function plugin(): WpPluginOptions
    {
        return new WpPluginOptions(
            pluginFile: self::$ownPlugin ? self::OWN_PLUGIN_FILE : self::PLUGIN_FILE,
            componentName: 'other',
            tablePrefix: 'other_',
            vendorDirectory: self::$ownPlugin ? DumpKernel::VENDOR : null,
            containerDirectory: self::$directory,
        );
    }

    protected static function facadeBase(): string
    {
        return OtherFacade::class;
    }

    protected static function hookFacade(): string
    {
        return OtherHookFacade::class;
    }

    protected static function modelBase(): string
    {
        return OtherModel::class;
    }

    protected static function moduleDirectories(): array
    {
        return [[__DIR__ . '/modules/other', 'Middag\WordPress\Tests\Fixture\Other\\']];
    }

    protected static function hostEntries(): array
    {
        return [AcmeKernel::MARKER, HostEventBridgeInterface::class, ComponentNameResolverInterface::class, ...self::INFRASTRUCTURE_ENTRIES, ...self::LOGGING_ENTRIES];
    }

    protected static function services(ContainerBuilder $builder): void
    {
        $builder->register(AcmeKernel::MARKER, stdClass::class)->setProperty('plugin', 'other');
    }
}
