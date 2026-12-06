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
use Middag\WordPress\Admin\AdminPageFallbackInterface;
use Middag\WordPress\Admin\AdminRouteRegistrar;
use Middag\WordPress\Admin\MenuPage;
use Middag\WordPress\Admin\SubMenuPage;
use Middag\WordPress\Http\Routing\WpRouter;
use Middag\WordPress\Runtime\WpProductOptions;
use Middag\WordPress\Security\WpCapabilityMap;
use Middag\WordPress\Tests\Runtime\Fixture\Admin\PageFallback;
use Middag\WordPress\Tests\Runtime\Fixture\Admin\ThingsController;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * A product with admin routes: its controller is discovered from
 * `Fixture/Admin` and read by id to load its routes into the router. Its
 * `wire()` registers the menu on `admin_menu` (main page on `/` and
 * `things.view`, a `things` sub-page on `/things` that inherits the key, a
 * `reports` sub-page on `/things/report` and `things.report`) and the admin
 * early entry on `admin_init`.
 *
 * @internal
 */
final class AdminKernel extends FixtureProductKernel
{
    /** The capability map: two domain keys, each mapped to a capability the plugin registers. */
    public const array CAPABILITIES = [
        'things.view' => 'admin_fixture_things_view',
        'things.report' => 'admin_fixture_things_report',
    ];

    /** @var null|Closure(ContainerBuilder): void a test's change to the container */
    public static ?Closure $change = null;

    /**
     * The menu tree, read by the tests as the product's `admin_menu` call.
     *
     * @return array{0: MenuPage, 1: list<SubMenuPage>}
     */
    public static function menu(): array
    {
        return [
            new MenuPage('Admin fixture', 'Admin fixture', 'things.view', routeBase: '/'),
            [
                new SubMenuPage('things', 'Things', 'Things', '/things'),
                new SubMenuPage('reports', 'Reports', 'Reports', '/things/report', 'things.report'),
            ],
        ];
    }

    protected static function product(): WpProductOptions
    {
        return new WpProductOptions(
            pluginFile: self::PLUGIN_FILE,
            componentName: 'admin-fixture',
            tablePrefix: 'admin_fixture_',
            capabilities: new WpCapabilityMap(self::CAPABILITIES, array_values(self::CAPABILITIES)),
        );
    }

    protected static function moduleDirectories(): array
    {
        return [[__DIR__, 'Middag\WordPress\Tests\Runtime\Fixture\Admin\\', 'sourceDirectory' => 'Admin']];
    }

    protected static function hostEntries(): array
    {
        return [ThingsController::class];
    }

    protected static function services(ContainerBuilder $builder): void
    {
        $builder->setAlias(AdminPageFallbackInterface::class, PageFallback::class);

        if (self::$change instanceof Closure) {
            (self::$change)($builder);
        }
    }

    protected function wire(): void
    {
        $this->on('admin_menu', static function (): void {
            $router = self::get(WpRouter::class);
            $registrar = self::get(AdminRouteRegistrar::class);

            if ($router instanceof WpRouter && $registrar instanceof AdminRouteRegistrar) {
                $router->scanAnnotations(self::container(), ThingsController::class);
                $registrar->register(...self::menu());
            }
        });
        $this->on('admin_init', static fn () => self::handle());
    }
}
