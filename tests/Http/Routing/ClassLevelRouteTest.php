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
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\RequestContext;

/**
 * @internal
 */
#[CoversClass(WpRouter::class)]
final class ClassLevelRouteTest extends TestCase
{
    #[Test]
    public function aClassLevelRouteGivesItsPathAndNameToEveryMethod(): void
    {
        $router = new WpRouter();
        $router->scanAnnotations(self::containerWith(ClassLevelRouteController::class), ClassLevelRouteController::class);

        $show = $router->getRoutes()->get('shop_show');
        $list = $router->getRoutes()->get('shop_list');

        self::assertNotNull($show);
        self::assertNotNull($list);
        self::assertSame('/shop/{id}', $show->getPath());
        self::assertSame('/shop/all', $list->getPath());
        self::assertSame([ClassLevelRouteController::class, 'show'], $show->getDefault('_controller'));
    }

    #[Test]
    public function theMethodLevelRouteKeepsItsMethodsAndRequirements(): void
    {
        $router = new WpRouter();
        $router->scanAnnotations(self::containerWith(ClassLevelRouteController::class), ClassLevelRouteController::class);

        $show = $router->getRoutes()->get('shop_show');

        self::assertSame(['GET'], $show?->getMethods());
        self::assertSame('\d+', $show?->getRequirement('id'));
        self::assertSame('shop_show', (new UrlMatcher($router->getRoutes(), new RequestContext()))->match('/shop/7')['_route']);
    }

    #[Test]
    public function aClassLevelRouteGeneratesItsUrl(): void
    {
        $router = new WpRouter();
        $router->scanAnnotations(self::containerWith(ClassLevelRouteController::class), ClassLevelRouteController::class);

        self::assertSame('/shop/7', $router->generateUrl('shop_show', ['id' => 7]));
    }

    /**
     * A container that holds the routed controller as a service: the route
     * loader never registers one.
     *
     * @param class-string $class
     */
    private static function containerWith(string $class): ContainerBuilder
    {
        $builder = new ContainerBuilder();
        $builder->register($class, $class);

        return $builder;
    }
}

#[Route('/shop', name: 'shop_')]
final class ClassLevelRouteController
{
    #[Route('/all', name: 'list', methods: ['GET'])]
    public function list(): Response
    {
        return new Response('list');
    }

    #[Route('/{id}', name: 'show', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function show(string $id): Response
    {
        return new Response('show ' . $id);
    }
}
