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
use Middag\WordPress\Runtime\WpProductOptions;
use Middag\WordPress\Security\WpCapabilityMap;
use Middag\WordPress\Tests\Runtime\Fixture\Front\OrdersController;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * A product with front routes: its controller is discovered from
 * `Fixture/Front`. Its `wire()` adds the routes and registers them on
 * `init`, and hooks the front entry on `template_redirect`, as the
 * documented composition does.
 *
 * @internal
 */
final class FrontKernel extends FixtureProductKernel
{
    public const string COMPONENT = 'front-fixture';

    public const array CAPABILITIES = ['orders.view' => 'front_fixture_orders_view'];

    /** @var null|Closure(ContainerBuilder): void a test's change to the container */
    public static ?Closure $change = null;

    /** @var null|Closure(PublicRouteRegistrar): void a test's routes instead of the default ones */
    public static ?Closure $routes = null;

    /**
     * The default routes of the product.
     */
    public static function addRoutes(PublicRouteRegistrar $public): void
    {
        $public->addRoute('order', '/orders/{id}', OrdersController::class, 'show', ['id' => '\d+'], ['GET']);
        $public->addRoute('hello', '/hello', OrdersController::class, 'hello', [], ['GET', 'HEAD']);
        $public->addRoute('submit', '/hello/submit', OrdersController::class, 'submit', [], ['POST']);
        $public->addRoute('webhook', '/hooks/{source}', OrdersController::class, 'webhook', ['source' => '[a-z]+'], ['POST']);
    }

    protected static function product(): WpProductOptions
    {
        return new WpProductOptions(
            pluginFile: self::PLUGIN_FILE,
            componentName: self::COMPONENT,
            tablePrefix: 'front_fixture_',
            capabilities: new WpCapabilityMap(self::CAPABILITIES, array_values(self::CAPABILITIES)),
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
                (self::$routes ?? self::addRoutes(...))($public);
                $public->register();
            }
        }, 5);
        $this->on('template_redirect', static fn () => self::handle());
    }
}
