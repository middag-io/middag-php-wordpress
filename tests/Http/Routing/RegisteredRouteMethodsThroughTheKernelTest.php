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

use Middag\WordPress\Http\Routing\WpRouter;
use Middag\WordPress\Http\WpHttpKernel;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Symfony\Bridge\PsrHttpMessage\Factory\HttpFoundationFactory;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\RequestContext;

/**
 * A route registered by hand through `WpRouter::register()` without methods
 * answers GET (and HEAD, which the matcher allows with GET) and refuses any
 * other method with a 405. A route registered with methods keeps them.
 *
 * Routes are registered on the WpRouter and dispatched by the WpHttpKernel.
 *
 * @internal
 */
#[CoversClass(WpRouter::class)]
final class RegisteredRouteMethodsThroughTheKernelTest extends TestCase
{
    #[Test]
    #[DataProvider('readMethods')]
    public function aRegisteredRouteWithoutMethodsAnswersARead(string $method): void
    {
        self::assertSame(200, $this->dispatch($method, '/implicit')->getStatusCode());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function readMethods(): iterable
    {
        yield 'GET' => ['GET'];

        yield 'HEAD' => ['HEAD'];
    }

    #[Test]
    #[DataProvider('writeMethods')]
    public function aRegisteredRouteWithoutMethodsRefusesAWriteWith405(string $method): void
    {
        $response = $this->dispatch($method, '/implicit');

        self::assertSame(405, $response->getStatusCode());
        self::assertStringNotContainsString('implicit-reached', (string) $response->getBody());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function writeMethods(): iterable
    {
        yield 'POST' => ['POST'];

        yield 'PUT' => ['PUT'];

        yield 'PATCH' => ['PATCH'];

        yield 'DELETE' => ['DELETE'];
    }

    #[Test]
    public function aRegisteredRouteWithExplicitMethodsKeepsThem(): void
    {
        self::assertSame(200, $this->dispatch('POST', '/post-only')->getStatusCode());
        self::assertSame(405, $this->dispatch('GET', '/post-only')->getStatusCode());
    }

    private function dispatch(string $method, string $path): ResponseInterface
    {
        $container = new Container();
        $container->set(RegisteredRouteMethodsFixtureController::class, new RegisteredRouteMethodsFixtureController());

        $router = new WpRouter();
        $router->register('registered_implicit', '/implicit', RegisteredRouteMethodsFixtureController::class, 'implicit');
        $router->register('registered_post_only', '/post-only', RegisteredRouteMethodsFixtureController::class, 'postOnly', methods: ['POST']);

        $psr17 = new Psr17Factory();
        $kernel = new WpHttpKernel(
            $container,
            $router->getRoutes(),
            new RequestContext(),
            new HttpFoundationFactory(),
            new PsrHttpFactory($psr17, $psr17, $psr17, $psr17),
        );

        return $kernel->handle(new ServerRequest($method, $path, ['Accept' => 'application/json']));
    }
}

/**
 * @internal
 */
final class RegisteredRouteMethodsFixtureController
{
    public function implicit(): JsonResponse
    {
        return new JsonResponse(['reached' => 'implicit-reached']);
    }

    public function postOnly(): JsonResponse
    {
        return new JsonResponse(['reached' => 'post-only']);
    }
}
