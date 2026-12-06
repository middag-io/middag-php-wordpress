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
use Middag\WordPress\Http\Routing\RestRouteAttributeRegistrar;
use Middag\WordPress\Runtime\WpComponentContext;
use Middag\WordPress\Tests\Http\RestKernelHarness;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Routing\Attribute\Route;
use WP_REST_Server;

/**
 * WP-008, rule 19: `#[Route]` routes register through the REST kernel; a
 * route without methods takes every method, and a field WordPress cannot
 * honour fails the registration.
 *
 * @internal
 */
#[CoversClass(RestRouteAttributeRegistrar::class)]
final class RestRouteAttributeRegistrarTest extends TestCase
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
    public function routesRegisterThroughTheKernelWithTheirWordPressPath(): void
    {
        $registrar = $this->registrar(AttributeItemsController::class);
        $registrar->addController(AttributeItemsController::class);

        $registrar->register();

        $routes = $GLOBALS['__wp_test_rest_routes'];
        self::assertSame('acme/v1', $routes[0]['namespace']);
        self::assertSame('/items/(?P<id>\d+)', $routes[0]['route']);
        self::assertSame(['GET'], $routes[0]['args']['methods']);
        self::assertArrayHasKey('permission_callback', $routes[0]['args']);
    }

    #[Test]
    public function aRouteWithoutMethodsTakesEveryMethod(): void
    {
        $registrar = $this->registrar(AttributeItemsController::class);
        $registrar->addController(AttributeItemsController::class);

        $registrar->register();

        $any = array_values(array_filter($GLOBALS['__wp_test_rest_routes'], static fn (array $route): bool => $route['route'] === '/items'));
        self::assertCount(1, $any);
        self::assertSame(WP_REST_Server::ALLMETHODS, $any[0]['args']['methods']);
    }

    #[Test]
    #[DataProvider('unsupportedFields')]
    public function anUnsupportedFieldFailsTheRegistration(string $controller, string $field): void
    {
        $registrar = $this->registrar($controller);
        $registrar->addController($controller);

        try {
            $registrar->register();
            self::fail(sprintf('The field "%s" was registered.', $field));
        } catch (LogicException $logicException) {
            self::assertStringContainsString($controller . '::store()', $logicException->getMessage());
            self::assertStringContainsString('#[Route(' . $field . ':', $logicException->getMessage());
        }

        self::assertSame([], $GLOBALS['__wp_test_rest_routes']);
    }

    /**
     * @return iterable<string, array{class-string, string}>
     */
    public static function unsupportedFields(): iterable
    {
        yield 'host' => [HostRouteController::class, 'host'];

        yield 'schemes' => [SchemesRouteController::class, 'schemes'];

        yield 'condition' => [ConditionRouteController::class, 'condition'];

        yield 'options' => [OptionsRouteController::class, 'options'];

        yield 'locale' => [LocaleRouteController::class, 'locale'];

        yield 'format' => [FormatRouteController::class, 'format'];

        yield 'stateless' => [StatelessRouteController::class, 'stateless'];

        yield 'alias' => [AliasRouteController::class, 'alias'];

        yield 'class-level host' => [ClassHostRouteController::class, 'host'];
    }

    #[Test]
    public function aControllerOutsideTheTaggedLocatorIsRefused(): void
    {
        $registrar = new RestRouteAttributeRegistrar(RestKernelHarness::kernel(), new WpComponentContext('acme', '1.0.0'), new ServiceLocator([]));
        $registrar->addController(AttributeItemsController::class);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('middag.rest_controller');

        $registrar->register();
    }

    /**
     * @param class-string $controller
     */
    private function registrar(string $controller): RestRouteAttributeRegistrar
    {
        return new RestRouteAttributeRegistrar(
            RestKernelHarness::kernel(),
            new WpComponentContext('acme', '1.0.0'),
            new ServiceLocator([$controller => static fn (): object => new $controller()]),
        );
    }
}

/**
 * @internal
 */
#[Auth(capabilities: ['items.view'])]
final class AttributeItemsController
{
    #[Route('/items/{id}', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function show(): void {}

    #[Route('/items')]
    public function any(): void {}
}

/** @internal */
#[Auth(capabilities: ['items.edit'])]
final class HostRouteController
{
    #[Route('/x', host: 'api.example.test', methods: ['POST'])]
    public function store(): void {}
}

/** @internal */
#[Auth(capabilities: ['items.edit'])]
final class SchemesRouteController
{
    #[Route('/x', methods: ['POST'], schemes: ['https'])]
    public function store(): void {}
}

/** @internal */
#[Auth(capabilities: ['items.edit'])]
final class ConditionRouteController
{
    #[Route('/x', methods: ['POST'], condition: 'true')]
    public function store(): void {}
}

/** @internal */
#[Auth(capabilities: ['items.edit'])]
final class OptionsRouteController
{
    #[Route('/x', options: ['compiler_class' => 'x'], methods: ['POST'])]
    public function store(): void {}
}

/** @internal */
#[Auth(capabilities: ['items.edit'])]
final class LocaleRouteController
{
    #[Route('/x', methods: ['POST'], locale: 'pt_BR')]
    public function store(): void {}
}

/** @internal */
#[Auth(capabilities: ['items.edit'])]
final class FormatRouteController
{
    #[Route('/x', methods: ['POST'], format: 'json')]
    public function store(): void {}
}

/** @internal */
#[Auth(capabilities: ['items.edit'])]
final class StatelessRouteController
{
    #[Route('/x', methods: ['POST'], stateless: true)]
    public function store(): void {}
}

/** @internal */
#[Auth(capabilities: ['items.edit'])]
final class AliasRouteController
{
    #[Route('/x', name: 'x', methods: ['POST'], alias: ['y'])]
    public function store(): void {}
}

/** @internal */
#[Auth(capabilities: ['items.edit'])]
#[Route('/prefix', host: 'api.example.test')]
final class ClassHostRouteController
{
    #[Route('/x', methods: ['POST'])]
    public function store(): void {}
}
