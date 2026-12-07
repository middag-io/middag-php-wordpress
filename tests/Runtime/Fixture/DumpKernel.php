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

use Closure;
use Middag\WordPress\Runtime\WpPluginOptions;
use Middag\WordPress\Tests\Fixture\Orders\Widget;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * A plugin whose library fingerprint can be computed, so its container is
 * dumped into the directory a test sets.
 *
 * @internal
 */
final class DumpKernel extends FixturePluginKernel
{
    public const string VENDOR = __DIR__ . '/dump-vendor';

    public static ?string $directory = null;

    /** @var null|Closure(): ?int the plugin's bearer token check, or null for none */
    public static ?Closure $bearerTokenCheck = null;

    /** @var null|Closure(ContainerBuilder): void the change services() makes, or null to keep the bootstrap wiring */
    public static ?Closure $change = null;

    protected static function plugin(): WpPluginOptions
    {
        return new WpPluginOptions(
            pluginFile: self::PLUGIN_FILE,
            componentName: 'dumped',
            tablePrefix: 'dumped_',
            bearerTokenCheck: self::$bearerTokenCheck,
            vendorDirectory: self::VENDOR,
            containerDirectory: self::$directory,
        );
    }

    protected static function moduleDirectories(): array
    {
        return [[OrdersKernel::ROOT, 'Middag\WordPress\Tests\Fixture\Orders\\']];
    }

    protected static function services(ContainerBuilder $builder): void
    {
        if (self::$change instanceof Closure) {
            (self::$change)($builder);
        }
    }

    protected static function hostEntries(): array
    {
        return [Widget::class];
    }
}
