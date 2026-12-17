<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Http\Routing;

use Middag\Framework\Http\Attribute\Auth;
use Middag\Framework\Http\Routing\RouteEnvironment;
use Middag\Framework\Http\Routing\RouteLoader;
use Middag\Framework\Shared\Util\Environment;
use Middag\WordPress\Http\Routing\RestRouteAttributeRegistrar;
use Middag\WordPress\Http\Routing\WpRouter;
use Middag\WordPress\Runtime\WpComponentContext;
use Middag\WordPress\Runtime\WpEnvironment;
use Middag\WordPress\Tests\Http\RestKernelHarness;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Decision (a) of middag-io/middag-php-framework#253: the adapter built its
 * route loader without an environment, so `#[Route(env: ...)]` never loaded on
 * WordPress, although API-STABILITY promises it. Both surfaces now build the
 * default loader with the host's route environment.
 *
 * @internal
 */
#[CoversClass(WpEnvironment::class)]
#[CoversClass(RestRouteAttributeRegistrar::class)]
#[CoversClass(WpRouter::class)]
final class RouteEnvironmentWiringTest extends TestCase
{
    /** The fixture controller whose route declares each route environment. */
    private const array CONTROLLERS = [
        RouteEnvironment::DEV => DevEnvRestController::class,
        RouteEnvironment::TEST => TestEnvRestController::class,
        RouteEnvironment::PROD => ProdEnvRestController::class,
    ];

    /** The path each fixture route declares. */
    private const array PATHS = [
        RouteEnvironment::DEV => '/in-dev',
        RouteEnvironment::TEST => '/in-test',
        RouteEnvironment::PROD => '/in-prod',
    ];

    protected function setUp(): void
    {
        $GLOBALS['__wp_test_rest_routes'] = [];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__wp_test_rest_routes'], $GLOBALS['__wp_test_filters']);
    }

    #[Test]
    public function theAdapterKeepsNoEnvironmentTableOfItsOwn(): void
    {
        // The adapter keeps no table: it hands the framework's environment to
        // the framework's own mapping, whatever the suite runs under.
        self::assertSame(
            RouteEnvironment::fromFrameworkEnvironment(Environment::getEnvironment()),
            WpEnvironment::routeEnvironment(),
        );
        self::assertContains(
            WpEnvironment::routeEnvironment(),
            [RouteEnvironment::DEV, RouteEnvironment::TEST, RouteEnvironment::PROD],
        );
    }

    #[Test]
    public function aRestRouteOfThisEnvironmentLoads(): void
    {
        $specs = $this->registrar(self::controllerOfCurrentEnvironment())->buildRoutes();

        self::assertCount(1, $specs, 'a route declaring the current env must load');
    }

    #[Test]
    public function aRestRouteOfAnotherEnvironmentIsLeftOut(): void
    {
        foreach (self::CONTROLLERS as $environment => $controller) {
            if ($environment === WpEnvironment::routeEnvironment()) {
                continue;
            }

            self::assertSame([], $this->registrar($controller)->buildRoutes(), $environment . ' must not load here');
        }
    }

    #[Test]
    public function aLoaderWithoutAnEnvironmentLoadsNoEnvRouteAtAll(): void
    {
        // What the adapter did before: `new RouteLoader()` with no env, which
        // the framework documents as "loads no route that declares env". Every
        // fixture here declares one, so the whole set disappears.
        foreach (self::CONTROLLERS as $controller) {
            $registrar = new RestRouteAttributeRegistrar(
                RestKernelHarness::kernel(),
                new WpComponentContext('acme', '1.0.0'),
                new ServiceLocator([$controller => static fn (): object => new $controller()]),
                new RouteLoader(),
            );
            $registrar->addController($controller);

            self::assertSame([], $registrar->buildRoutes());
        }
    }

    #[Test]
    public function aRestRouteWithoutAnEnvironmentAlwaysLoads(): void
    {
        self::assertCount(1, $this->registrar(NoEnvRestController::class)->buildRoutes());
    }

    #[Test]
    public function theFrontRouterHonoursTheEnvironmentToo(): void
    {
        // The other surface takes the same default, so one cannot honour env
        // while the other ignores it.
        $router = new WpRouter();

        foreach (self::CONTROLLERS as $controller) {
            $router->scanAnnotations(
                new ServiceLocator([$controller => static fn (): object => new $controller()]),
                $controller,
            );
        }

        $paths = [];

        foreach ($router->getRoutes() as $route) {
            $paths[] = $route->getPath();
        }

        self::assertSame([self::PATHS[WpEnvironment::routeEnvironment()]], $paths);
    }

    private static function controllerOfCurrentEnvironment(): string
    {
        return self::CONTROLLERS[WpEnvironment::routeEnvironment()];
    }

    private function registrar(string $controller): RestRouteAttributeRegistrar
    {
        $registrar = new RestRouteAttributeRegistrar(
            RestKernelHarness::kernel(),
            new WpComponentContext('acme', '1.0.0'),
            new ServiceLocator([$controller => static fn (): object => new $controller()]),
        );
        $registrar->addController($controller);

        return $registrar;
    }
}

/**
 * @internal
 */
#[Auth(login: false)]
final class TestEnvRestController
{
    #[Route('/in-test', methods: ['GET'], env: 'test')]
    public function index(): void {}
}

/**
 * @internal
 */
#[Auth(login: false)]
final class ProdEnvRestController
{
    #[Route('/in-prod', methods: ['GET'], env: 'prod')]
    public function index(): void {}
}

/**
 * @internal
 */
#[Auth(login: false)]
final class DevEnvRestController
{
    #[Route('/in-dev', methods: ['GET'], env: 'dev')]
    public function index(): void {}
}

/**
 * @internal
 */
#[Auth(login: false)]
final class NoEnvRestController
{
    #[Route('/always', methods: ['GET'])]
    public function index(): void {}
}
