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
use Middag\WordPress\Http\Routing\RestRouteAttributeRegistrar;
use Middag\WordPress\Http\WpRestKernel;
use Middag\WordPress\Runtime\WpComponentContext;
use Middag\WordPress\Tests\Http\RestKernelHarness;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Decision (b) of middag-io/middag-php-framework#253: a default declared only
 * on `#[Route]` reaches the action. WordPress passes the URL captures and
 * nothing else, so the adapter carries the defaults with the route and writes
 * them under the captures.
 *
 * @internal
 */
#[CoversClass(RestRouteAttributeRegistrar::class)]
#[CoversClass(WpRestKernel::class)]
final class RestRouteDefaultsTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['__wp_test_rest_routes'] = [];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__wp_test_rest_routes'], $GLOBALS['__wp_test_filters']);
    }

    #[Test]
    public function aRouteDefaultTravelsWithTheRouteSpec(): void
    {
        $specs = $this->registrar(DefaultsController::class)->buildRoutes();

        self::assertSame(['format' => 'full', 'archived' => false], $specs[0]['defaults']);
    }

    #[Test]
    public function symfonyOwnDefaultsAreLeftOut(): void
    {
        $specs = $this->registrar(DefaultsController::class)->buildRoutes();

        // Symfony always writes `_controller`; it is the framework's
        // business, never the action's. (A route cannot declare `_locale`
        // here: the registrar refuses `locale:` outright, because a
        // WordPress REST route cannot honour it.)
        // Symfony's loader always writes `_controller`, so its absence here
        // is the filter at work. (A route cannot declare `_locale`: the
        // registrar refuses `locale:` outright, because a WordPress REST
        // route cannot honour it.)
        self::assertArrayNotHasKey('_controller', $specs[0]['defaults']);
        self::assertNotSame([], $specs[0]['defaults'], 'the developer-declared defaults are still there');
    }

    #[Test]
    public function aRouteWithoutDefaultsCarriesAnEmptyMap(): void
    {
        $specs = $this->registrar(PlainController::class)->buildRoutes();

        self::assertSame([], $specs[0]['defaults']);
    }

    #[Test]
    public function theRegisteredRouteCarriesTheDefaultsForTheRequest(): void
    {
        $registrar = $this->registrar(DefaultsController::class);
        $registrar->addController(DefaultsController::class);
        $registrar->register();

        $args = $GLOBALS['__wp_test_rest_routes'][0]['args'];

        self::assertSame(['format' => 'full', 'archived' => false], $args[WpRestKernel::DEFAULTS_KEY]);
    }

    #[Test]
    public function aDefaultBecomesARequestAttribute(): void
    {
        $request = new Request();

        WpRestKernel::applyRouteDefaults($request, ['format' => 'full', 'archived' => false]);

        self::assertSame('full', $request->attributes->get('format'));
        self::assertFalse($request->attributes->get('archived'));
    }

    #[Test]
    public function aCaptureOfTheSameNameWinsOverTheDefault(): void
    {
        $request = new Request();
        $request->attributes->set('format', 'short');

        WpRestKernel::applyRouteDefaults($request, ['format' => 'full']);

        self::assertSame('short', $request->attributes->get('format'), 'the URL capture decides, as in Symfony');
    }

    #[Test]
    public function noDefaultsLeavesTheRequestAsItWas(): void
    {
        $request = new Request();
        $request->attributes->set('id', '7');

        WpRestKernel::applyRouteDefaults($request, []);

        self::assertSame(['id' => '7'], $request->attributes->all());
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
final class DefaultsController
{
    #[Route('/reports', defaults: ['format' => 'full', 'archived' => false], methods: ['GET'])]
    public function index(): void {}
}

/**
 * @internal
 */
#[Auth(login: false)]
final class PlainController
{
    #[Route('/plain', methods: ['GET'])]
    public function index(): void {}
}
