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

use LogicException;
use Middag\Framework\Http\Attribute\Auth;
use Middag\WordPress\Http\Contract\RestControllerInterface;
use Middag\WordPress\Http\Routing\RestRoute;
use Middag\WordPress\Http\Routing\RestRouteRegistrar;
use Middag\WordPress\Http\WpRestKernel;
use Middag\WordPress\Runtime\WpComponentContext;
use Middag\WordPress\Tests\Http\ConfigurableRestRequest;
use Middag\WordPress\Tests\Http\RestKernelHarness;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ServiceLocator;
use WP_Error;

/**
 * WP-008, rule 19: the imperative registrar registers every listed route
 * through the REST kernel and reads `#[Auth]` through the gate.
 *
 * @internal
 */
#[CoversClass(RestRouteRegistrar::class)]
final class RestRouteRegistrarTest extends TestCase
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
    public function theNamespaceIsTheComponentAndTheVersion(): void
    {
        self::assertSame('acme/v1', $this->registrar([])->getNamespace());
        self::assertSame('acme/v2', (new RestRouteRegistrar(new ServiceLocator([]), RestKernelHarness::kernel(), new WpComponentContext('acme', '1.0.0'), 'v2'))->getNamespace());
    }

    #[Test]
    public function readsAuthThroughTheGate(): void
    {
        $registrar = $this->registrar([ListedItemsController::class => static fn (): ListedItemsController => new ListedItemsController()]);
        $registrar->addController(ListedItemsController::class);

        $registrar->register();

        $routes = $GLOBALS['__wp_test_rest_routes'];
        self::assertCount(2, $routes);
        self::assertSame(['acme/v1', '/items/(?P<id>\d+)', ['GET']], [$routes[0]['namespace'], $routes[0]['route'], $routes[0]['args']['methods']]);
        self::assertSame(['DELETE'], $routes[1]['args']['methods']);
        self::assertSame([ListedItemsController::class, 'show'], \array_slice($routes[0]['args'][WpRestKernel::HANDLER_KEY], 1));

        // The permission callback is the gate's: an anonymous caller is
        // refused on a route whose access is the action's #[Auth].
        $GLOBALS['__wp_test_did_action'] = ['init' => 1];
        $GLOBALS['__wp_test_options'] = ['home' => 'https://example.test', 'siteurl' => 'https://example.test'];

        try {
            $denied = ($routes[0]['args']['permission_callback'])(new ConfigurableRestRequest());
        } finally {
            unset($GLOBALS['__wp_test_did_action'], $GLOBALS['__wp_test_options']);
        }

        self::assertInstanceOf(WP_Error::class, $denied);
        self::assertSame('unauthorized', $denied->get_error_code());
    }

    #[Test]
    public function aControllerOutsideTheTaggedLocatorIsRefused(): void
    {
        $registrar = $this->registrar([]);
        $registrar->addController(ListedItemsController::class);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('middag.rest_controller');

        $registrar->register();
    }

    /**
     * @param array<string, callable(): object> $controllers
     */
    private function registrar(array $controllers): RestRouteRegistrar
    {
        return new RestRouteRegistrar(new ServiceLocator($controllers), RestKernelHarness::kernel(), new WpComponentContext('acme', '1.0.0'));
    }
}

/**
 * @internal
 */
#[Auth(capabilities: ['items.view'])]
final class ListedItemsController implements RestControllerInterface
{
    public function routes(): array
    {
        return [new RestRoute('/items/(?P<id>\d+)', 'get', 'show'), new RestRoute('/items/(?P<id>\d+)', 'DELETE', 'destroy')];
    }

    public function show(): void {}

    #[Auth(capabilities: ['items.edit'])]
    public function destroy(): void {}
}
