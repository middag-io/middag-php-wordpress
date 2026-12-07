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
use Middag\WordPress\Http\Routing\PublicRouteRegistrar;
use Middag\WordPress\Runtime\WpPluginOptions;
use Middag\WordPress\Security\WpCapabilityMap;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * A second front plugin with the same routes, and so the same rewrite
 * regexes, as {@see FrontKernel}: WordPress stores one rule per regex, so one
 * of the two serves.
 *
 * @internal
 */
final class FrontTwinKernel extends FixturePluginKernel
{
    public const string COMPONENT = 'front-twin';

    /** @var null|Closure(ContainerBuilder): void a test's change to the container */
    public static ?Closure $change = null;

    protected static function plugin(): WpPluginOptions
    {
        return new WpPluginOptions(
            pluginFile: self::PLUGIN_FILE,
            componentName: self::COMPONENT,
            tablePrefix: 'front_twin_',
            capabilities: new WpCapabilityMap(FrontKernel::CAPABILITIES, array_values(FrontKernel::CAPABILITIES)),
        );
    }

    protected static function moduleDirectories(): array
    {
        return [[__DIR__, 'Middag\WordPress\Tests\Runtime\Fixture\Front\\', 'sourceDirectory' => 'Front']];
    }

    protected static function services(ContainerBuilder $builder): void
    {
        if (self::$change instanceof Closure) {
            (self::$change)($builder);
        }
    }

    protected function wire(): void
    {
        $this->on('init', static function (): void {
            $public = self::get(PublicRouteRegistrar::class);

            if ($public instanceof PublicRouteRegistrar) {
                FrontKernel::addRoutes($public);
                $public->register();
            }
        }, 5);
        $this->on('template_redirect', static fn () => self::handle());
    }
}
