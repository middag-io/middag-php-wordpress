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
use Middag\WordPress\Tests\Fixture\Acme\GreeterConsumer;
use stdClass;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * First plugin of the two-plugin fixtures.
 *
 * @internal
 */
final class AcmeKernel extends FixturePluginKernel
{
    public const string MARKER = 'fixture.marker';

    /** A host entry whose own dependency is missing when it is built. */
    public const string BROKEN_ENTRY = 'fixture.broken_entry';

    /** The plugin file of the plugin's own plugin directory, used when {@see $ownPlugin} is set. */
    public const string OWN_PLUGIN_FILE = __DIR__ . '/plugins/acme/acme.php';

    /** Whether the plugin boots from its own plugin directory, with a computable library fingerprint. */
    public static bool $ownPlugin = false;

    /** The container dump directory, or null for the default. */
    public static ?string $directory = null;

    /** Hooks wire() adds, counted per process by the tests. */
    public static int $wireCount = 0;

    protected static function plugin(): WpPluginOptions
    {
        return new WpPluginOptions(
            pluginFile: self::$ownPlugin ? self::OWN_PLUGIN_FILE : self::PLUGIN_FILE,
            componentName: 'acme',
            tablePrefix: 'acme_',
            vendorDirectory: self::$ownPlugin ? DumpKernel::VENDOR : null,
            containerDirectory: self::$directory,
        );
    }

    protected static function facadeBase(): string
    {
        return AcmeFacade::class;
    }

    protected static function hookFacade(): string
    {
        return AcmeHookFacade::class;
    }

    protected static function modelBase(): string
    {
        return AcmeModel::class;
    }

    protected static function moduleDirectories(): array
    {
        return [[__DIR__ . '/modules/acme', 'Middag\WordPress\Tests\Fixture\Acme\\']];
    }

    protected static function hostEntries(): array
    {
        return [self::MARKER, self::BROKEN_ENTRY, GreeterConsumer::class, HostEventBridgeInterface::class, ComponentNameResolverInterface::class, ...self::INFRASTRUCTURE_ENTRIES, ...self::LOGGING_ENTRIES];
    }

    protected static function services(ContainerBuilder $builder): void
    {
        $builder->register(self::MARKER, stdClass::class)->setProperty('plugin', 'acme');
        $builder->register(self::BROKEN_ENTRY, stdClass::class)->setFactory([MissingDependencyFactory::class, 'create']);
    }

    protected function wire(): void
    {
        ++self::$wireCount;
        $this->on('init', static function (): void {});
    }
}
