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
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RequestContext;

/**
 * @internal
 */
#[CoversClass(WpRouter::class)]
final class WpRouterUrlGeneratorParityTest extends TestCase
{
    /**
     * @param array<string, mixed> $parameters
     */
    #[Test]
    #[DataProvider('generations')]
    public function generateMatchesTheSymfonyGenerator(string $name, array $parameters, int $type): void
    {
        [$router, $symfony] = $this->pair();

        self::assertSame($symfony->generate($name, $parameters, $type), $router->generate($name, $parameters, $type));
        self::assertSame($router->generate($name, $parameters, $type), $router->generateUrl($name, $parameters, $type));
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, int}>
     */
    public static function generations(): iterable
    {
        yield 'path parameter' => ['things_show', ['id' => 42], UrlGeneratorInterface::ABSOLUTE_PATH];

        yield 'extra parameter goes to the query string' => ['things_show', ['id' => 42, 'tab' => 'notes'], UrlGeneratorInterface::ABSOLUTE_PATH];

        yield 'relative path' => ['things_show', ['id' => 7], UrlGeneratorInterface::RELATIVE_PATH];

        yield 'absolute url' => ['things_show', ['id' => 42], UrlGeneratorInterface::ABSOLUTE_URL];

        yield 'optional parameter' => ['things_index', [], UrlGeneratorInterface::ABSOLUTE_PATH];

        yield 'absolute url with a query string' => ['things_index', ['page' => 2], UrlGeneratorInterface::ABSOLUTE_URL];
    }

    #[Test]
    public function setContextIsHonouredAndGetContextReturnsTheSameObject(): void
    {
        [$router, $symfony] = $this->pair();

        $context = new RequestContext('/sub', 'GET', 'other.example', 'https', 80, 8443);
        $router->setContext($context);
        $symfony->setContext($context);

        self::assertSame($context, $router->getContext());
        self::assertSame($symfony->getContext(), $router->getContext());
        self::assertSame(
            $symfony->generate('things_show', ['id' => 1], UrlGeneratorInterface::ABSOLUTE_URL),
            $router->generate('things_show', ['id' => 1], UrlGeneratorInterface::ABSOLUTE_URL),
        );
        self::assertSame('https://other.example:8443/sub/things/1', $router->generate('things_show', ['id' => 1], UrlGeneratorInterface::ABSOLUTE_URL));
    }

    #[Test]
    public function theContextIsNeverNull(): void
    {
        self::assertInstanceOf(RequestContext::class, (new WpRouter())->getContext());
    }

    /**
     * @return array{WpRouter, UrlGenerator}
     */
    private function pair(): array
    {
        $router = new WpRouter();
        $router->register('things_show', '/things/{id}', FixtureRoutedController::class, 'show', ['id' => '[0-9]+']);
        $router->register('things_index', '/things/{page}', FixtureRoutedController::class, 'index');
        $router->getRoutes()->get('things_index')?->setDefault('page', 1);

        $context = new RequestContext('', 'GET', 'site.example', 'https');
        $router->setContext($context);

        return [$router, new UrlGenerator($router->getRoutes(), $context)];
    }
}
