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
use Middag\WordPress\Runtime\WpPluginOptions;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * A plugin whose one module row is the module set a test chooses.
 *
 * @internal
 */
final class ModulesKernel extends FixturePluginKernel
{
    public const string ORDERED = 'Ordered';

    public const string CYCLE = 'Cycle';

    public const string MISSING = 'Missing';

    public const string THROWING = 'Throwing';

    public const string OWNED = 'Owned';

    public static string $set = self::ORDERED;

    /** @var null|Closure(ContainerBuilder): void */
    public static ?Closure $services = null;

    protected static function plugin(): WpPluginOptions
    {
        return new WpPluginOptions(pluginFile: self::PLUGIN_FILE, componentName: 'modules', tablePrefix: 'modules_');
    }

    protected static function services(ContainerBuilder $builder): void
    {
        (self::$services ?? static fn (): null => null)($builder);
    }

    protected static function moduleDirectories(): array
    {
        return [[__DIR__ . '/ModuleSets', 'Middag\WordPress\Tests\Runtime\Fixture\ModuleSets\\' . self::$set . '\\', 'sourceDirectory' => self::$set]];
    }
}
