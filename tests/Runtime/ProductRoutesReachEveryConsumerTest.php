<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Runtime;

use Middag\Framework\Http\Console\RoutesAccessCommand;
use Middag\Framework\Http\HttpKernelFactory;
use Middag\WordPress\Http\Routing\WpRouter;
use Middag\WordPress\Runtime\WpBootstrap;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Tests\Runtime\Fixture\Admin\ThingsController;
use Middag\WordPress\Tests\Runtime\Fixture\AdminKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\RouteCollection;

/**
 * WP-007 and WP-008: the routes a product adds to its router are the one
 * collection of its compiled container. The kernel's RouterListener, the
 * CorsListener and the `middag:routes:access` command read the id
 * `RouteCollection`, which the framework registers empty when the host binds
 * none; the library binds it to the router's own collection, so a route the
 * router holds is matched, has its CORS policy and is listed, and a path the
 * router does not hold is none of the three.
 *
 * @internal
 */
#[CoversClass(WpBootstrap::class)]
#[CoversClass(WpRouter::class)]
final class ProductRoutesReachEveryConsumerTest extends TestCase
{
    protected function setUp(): void
    {
        WpKernel::resetAll();
        ThingsController::$ran = [];
        $GLOBALS['__wp_test_logged_in'] = true;
        $GLOBALS['__wp_test_user_id'] = 7;
        $GLOBALS['__wp_test_caps'] = [AdminKernel::CAPABILITIES['things.view'] => true];
        $GLOBALS['__wp_test_options'] = ['home' => 'https://example.test', 'siteurl' => 'https://example.test'];

        AdminKernel::init();
        $router = AdminKernel::get(WpRouter::class);
        self::assertInstanceOf(WpRouter::class, $router);
        $router->scanAnnotations(AdminKernel::container(), ThingsController::class);
    }

    protected function tearDown(): void
    {
        WpKernel::resetAll();
        unset($GLOBALS['__wp_test_logged_in'], $GLOBALS['__wp_test_user_id'], $GLOBALS['__wp_test_caps'], $GLOBALS['__wp_test_options']);
    }

    #[Test]
    public function theContainerCollectionIsTheRoutersCollection(): void
    {
        $router = AdminKernel::get(WpRouter::class);
        self::assertInstanceOf(WpRouter::class, $router);

        $command = AdminKernel::get(HttpKernelFactory::ROUTES_ACCESS_COMMAND_ID);
        self::assertInstanceOf(RoutesAccessCommand::class, $command);

        // The access command reads the report's merged collection of the
        // three surfaces (WP-008, rule 27), built from the router's routes
        // when the command is created.
        $routes = (new ReflectionProperty(RoutesAccessCommand::class, 'routes'))->getValue($command);
        self::assertInstanceOf(RouteCollection::class, $routes);
        self::assertSame($router->getRoutes()->get('things_index')?->getPath(), $routes->get('admin:things_index')?->getPath());
    }

    #[Test]
    public function theKernelMatchesAProductRouteAndRunsItsController(): void
    {
        $response = $this->kernel()->handle(Request::create('https://example.test/things'));

        // Before the binding the kernel matched against the empty framework
        // collection and answered 404 for every product route.
        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame('<p>things</p>', $response->getContent());
        self::assertSame(['index'], ThingsController::$ran);
    }

    #[Test]
    public function theCorsPreflightResolvesTheProductRoutePolicy(): void
    {
        $response = $this->kernel()->handle($this->preflight('/things'));

        self::assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode());
        self::assertSame('https://app.example', $response->headers->get('Access-Control-Allow-Origin'));
        self::assertSame([], ThingsController::$ran, 'A preflight never runs the action.');
    }

    #[Test]
    public function theRoutesAccessCommandListsTheProductRoute(): void
    {
        $names = array_column($this->accessReport(), 'name');

        self::assertContains('admin:things_index', $names);
        self::assertContains('admin:things_store', $names);
        self::assertNotContains('admin:nowhere', $names);
    }

    #[Test]
    public function aPathOutsideTheCollectionIsNoneOfTheThree(): void
    {
        $response = $this->kernel()->handle(Request::create('https://example.test/nowhere'));
        self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());

        $preflight = $this->kernel()->handle($this->preflight('/nowhere'));
        self::assertNull($preflight->headers->get('Access-Control-Allow-Origin'), 'No CORS policy resolves for a path outside the collection.');
        self::assertNotSame(Response::HTTP_NO_CONTENT, $preflight->getStatusCode());

        foreach ($this->accessReport() as $row) {
            self::assertNotSame('/nowhere', $row['path'] ?? null);
        }

        self::assertSame([], ThingsController::$ran);
    }

    private function kernel(): HttpKernelInterface
    {
        $kernel = AdminKernel::get(HttpKernelFactory::KERNEL_ID);
        self::assertInstanceOf(HttpKernelInterface::class, $kernel);

        return $kernel;
    }

    private function preflight(string $path): Request
    {
        return Request::create('https://example.test' . $path, 'OPTIONS', [], [], [], [
            'HTTP_ORIGIN' => 'https://app.example',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET',
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function accessReport(): array
    {
        $command = AdminKernel::get(HttpKernelFactory::ROUTES_ACCESS_COMMAND_ID);
        self::assertInstanceOf(Command::class, $command);

        $tester = new CommandTester($command);
        $tester->execute(['--format' => 'json']);

        $decoded = json_decode($tester->getDisplay(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertIsArray($decoded['routes']);

        return array_values($decoded['routes']);
    }
}
