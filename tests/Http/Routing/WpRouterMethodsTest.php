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
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Exception\MethodNotAllowedException;
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\RequestContext;

/**
 * @internal
 */
#[CoversClass(WpRouter::class)]
final class WpRouterMethodsTest extends TestCase
{
    #[Test]
    #[DataProvider('methods')]
    public function aRouteWithNoMethodsMatchesEveryMethod(string $method): void
    {
        $router = new WpRouter();
        $router->register('things_index', '/things', FixtureRoutedController::class, 'index');

        self::assertSame([], $router->getRoutes()->get('things_index')?->getMethods());
        self::assertSame('things_index', $this->match($router, $method)['_route']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function methods(): iterable
    {
        foreach (['GET', 'POST', 'PUT', 'PATCH', 'DELETE'] as $method) {
            yield $method => [$method];
        }
    }

    #[Test]
    public function methodsAreStoredUpperCased(): void
    {
        $router = new WpRouter();
        $router->register('things_create', '/things', FixtureRoutedController::class, 'index', [], ['post']);

        self::assertSame(['POST'], $router->getRoutes()->get('things_create')?->getMethods());
        self::assertSame('things_create', $this->match($router, 'POST')['_route']);
    }

    #[Test]
    public function aRouteRegisteredWithPostRefusesGet(): void
    {
        $router = new WpRouter();
        $router->register('things_create', '/things', FixtureRoutedController::class, 'index', [], ['post']);

        $this->expectException(MethodNotAllowedException::class);

        $this->match($router, 'GET');
    }

    /**
     * @return array<string, mixed>
     */
    private function match(WpRouter $router, string $method): array
    {
        return (new UrlMatcher($router->getRoutes(), new RequestContext('', $method)))->match('/things');
    }
}
