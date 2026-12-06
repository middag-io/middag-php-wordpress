<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Http\Fixture;

use Middag\Framework\Kernel\Container\HostVisibilityPass;
use Middag\WordPress\Http\Routing\PublicRouteRegistrar;
use Middag\WordPress\Runtime\WpProductOptions;
use Middag\WordPress\Security\WpCapabilityMap;
use Middag\WordPress\Tests\Http\RecordingEmitter;
use Middag\WordPress\Tests\Integration\Http\Fixture\Front\PagesController;
use Middag\WordPress\Tests\Runtime\Fixture\FixtureProductKernel;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

/**
 * A product booted on a real WordPress with front routes: its controller is
 * discovered from `Fixture/Front`; its front entry emits into a recording
 * emitter. The test adds the routes and registers them, as `wire()` does on
 * `init` in a plugin.
 *
 * @internal
 */
final class FrontFixtureKernel extends FixtureProductKernel
{
    public const string COMPONENT = 'front-it';

    public const array CAPABILITIES = ['orders.view' => 'front_it_orders_view'];

    public const string EMITTER_ID = 'test.front_it_emitter';

    /**
     * True in the `php -S` router of the tests over real HTTP: the front entry
     * keeps the production emitter, so the status line PHP sends is checked.
     */
    public static bool $realEmitter = false;

    public static function addRoutes(PublicRouteRegistrar $public): void
    {
        $public->addRoute('order', '/front-it/orders/{id}', PagesController::class, 'order', ['id' => '\d+'], ['GET']);
        $public->addRoute('welcome', '/front-it/welcome', PagesController::class, 'welcome', [], ['GET']);
    }

    protected static function product(): WpProductOptions
    {
        return new WpProductOptions(
            pluginFile: self::PLUGIN_FILE,
            componentName: self::COMPONENT,
            tablePrefix: 'front_it_',
            capabilities: new WpCapabilityMap(self::CAPABILITIES, array_values(self::CAPABILITIES)),
        );
    }

    protected static function moduleDirectories(): array
    {
        return [[__DIR__, 'Middag\WordPress\Tests\Integration\Http\Fixture\Front\\', 'sourceDirectory' => 'Front']];
    }

    protected static function services(ContainerBuilder $builder): void
    {
        if (self::$realEmitter) {
            return;
        }

        $builder->register(self::EMITTER_ID, RecordingEmitter::class)->addTag(HostVisibilityPass::HOST_ENTRY_TAG);
        $builder->getDefinition(PublicRouteRegistrar::class)->replaceArgument(5, new Reference(self::EMITTER_ID));
    }
}
