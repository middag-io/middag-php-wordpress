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
use Middag\Framework\Kernel\Contract\HostComponentContextInterface;
use Middag\WordPress\Http\Contract\RestControllerInterface;
use Middag\WordPress\Http\Routing\RestRouteRegistrar;
use Middag\WordPress\Tests\Http\RestKernelFixture;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\NotFoundExceptionInterface;

/**
 * @internal
 */
#[CoversClass(RestRouteRegistrar::class)]
final class RestRouteRegistrarTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // RestRouteRegistrar touches no WordPress globals; isolate the static
        // recorders on the local support doubles instead.
        RouteRegistrarTestController::$namespaces = [];
        RouteRegistrarTestController::$constructions = 0;
        RouteRegistrarTestPlainClass::$constructions = 0;
    }

    #[Test]
    public function getNamespaceDerivesFromComponentNameWithDefaultVersion(): void
    {
        $registrar = new RestRouteRegistrar(RestKernelFixture::locator([]), $this->context('acme'));

        self::assertSame('acme/v1', $registrar->getNamespace());
    }

    #[Test]
    public function getNamespaceHonoursTheConfiguredApiVersion(): void
    {
        $registrar = new RestRouteRegistrar(RestKernelFixture::locator([]), $this->context('acme'), 'v2');

        self::assertSame('acme/v2', $registrar->getNamespace());
    }

    #[Test]
    public function registerDoesNothingWhenNoControllersAreRegistered(): void
    {
        $registrar = new RestRouteRegistrar(RestKernelFixture::locator([]), $this->context('acme'));
        $registrar->register();

        self::assertSame([], RouteRegistrarTestController::$namespaces);
    }

    #[Test]
    public function registerReadsTheControllerFromTheLocator(): void
    {
        $controller = new RouteRegistrarTestController();
        RouteRegistrarTestController::$constructions = 0;

        $registrar = new RestRouteRegistrar(
            RestKernelFixture::locator([RouteRegistrarTestController::class => $controller]),
            $this->context('acme'),
            'v2',
        );
        $registrar->addController(RouteRegistrarTestController::class);
        $registrar->register();

        self::assertSame(['acme/v2'], RouteRegistrarTestController::$namespaces);
        self::assertSame(0, RouteRegistrarTestController::$constructions);
    }

    #[Test]
    public function aControllerOutsideTheLocatorIsAnError(): void
    {
        $registrar = new RestRouteRegistrar(RestKernelFixture::locator([]), $this->context('acme'));
        $registrar->addController(RouteRegistrarTestController::class);

        try {
            $registrar->register();
            self::fail('A controller the locator does not hold must not be built.');
        } catch (NotFoundExceptionInterface) {
            self::assertSame(0, RouteRegistrarTestController::$constructions);
            self::assertSame([], RouteRegistrarTestController::$namespaces);
        }
    }

    #[Test]
    public function registerSkipsALocatorServiceThatIsNotARestController(): void
    {
        $registrar = new RestRouteRegistrar(
            RestKernelFixture::locator([RouteRegistrarTestPlainClass::class => new RouteRegistrarTestPlainClass()]),
            $this->context('acme'),
        );
        $registrar->addController(RouteRegistrarTestPlainClass::class);
        $registrar->register();

        self::assertSame([], RouteRegistrarTestController::$namespaces);
    }

    #[Test]
    public function registerProcessesEveryRegisteredControllerWithTheDerivedNamespace(): void
    {
        $registrar = new RestRouteRegistrar(
            RestKernelFixture::locator([
                RouteRegistrarTestController::class => static fn (): RouteRegistrarTestController => new RouteRegistrarTestController(),
            ]),
            $this->context('acme'),
            'v2',
        );
        $registrar->addController(RouteRegistrarTestController::class);
        $registrar->addController(RouteRegistrarTestController::class);
        $registrar->register();

        self::assertSame(['acme/v2', 'acme/v2'], RouteRegistrarTestController::$namespaces);
        self::assertSame(2, RouteRegistrarTestController::$constructions);
    }

    /**
     * The imperative base authorizes through its permission callbacks and
     * never reads #[Auth], so a declaration anywhere on the controller's path
     * is refused before any route is registered, instead of being ignored.
     *
     * @param class-string<RestControllerInterface> $controllerClass
     */
    #[Test]
    #[DataProvider('controllersDeclaringAuth')]
    public function registerRefusesAControllerThatDeclaresAuth(string $controllerClass): void
    {
        $registrar = new RestRouteRegistrar(
            RestKernelFixture::locator([$controllerClass => static fn (): object => new $controllerClass()]),
            $this->context('acme'),
        );
        $registrar->addController($controllerClass);

        try {
            $registrar->register();
            self::fail('A controller that declares #[Auth] must be refused.');
        } catch (LogicException $logicException) {
            self::assertStringContainsString($controllerClass . ' declares #[Auth]', $logicException->getMessage());
        }

        self::assertSame([], RouteRegistrarTestController::$namespaces);
    }

    /**
     * @return iterable<string, array{0: class-string<RestControllerInterface>}>
     */
    public static function controllersDeclaringAuth(): iterable
    {
        yield 'on the class' => [RouteRegistrarAuthOnClassController::class];

        yield 'on a method' => [RouteRegistrarAuthOnMethodController::class];

        yield 'on an ancestor' => [RouteRegistrarAuthOnAncestorController::class];

        yield 'in a trait' => [RouteRegistrarAuthInTraitController::class];

        yield 'on a trait method' => [RouteRegistrarAuthOnTraitMethodController::class];
    }

    private function context(string $componentName = 'acme'): HostComponentContextInterface
    {
        $context = $this->createStub(HostComponentContextInterface::class);
        $context->method('componentName')->willReturn($componentName);

        return $context;
    }
}

/**
 * REST controller double: records the namespace passed to registerRoutes() and
 * counts constructions so the container-resolve vs. new-instantiation branches
 * of RestRouteRegistrar::register() can be told apart.
 *
 * @internal
 */
final class RouteRegistrarTestController implements RestControllerInterface
{
    /** @var list<string> */
    public static array $namespaces = [];

    public static int $constructions = 0;

    public function __construct()
    {
        ++self::$constructions;
    }

    public function registerRoutes(string $namespace): void
    {
        self::$namespaces[] = $namespace;
    }
}

/**
 * Plain class that does NOT implement RestControllerInterface, used to exercise
 * the instanceof skip branch.
 *
 * @internal
 */
final class RouteRegistrarTestPlainClass
{
    public static int $constructions = 0;

    public function __construct()
    {
        ++self::$constructions;
    }
}

/**
 * Records the namespace like {@see RouteRegistrarTestController}, so a refused
 * controller is proven never to reach registerRoutes().
 *
 * @internal
 */
abstract class RouteRegistrarAuthFixture implements RestControllerInterface
{
    public function registerRoutes(string $namespace): void
    {
        RouteRegistrarTestController::$namespaces[] = $namespace;
    }
}

/** @internal */
#[Auth(capabilities: ['manage_options'])]
final class RouteRegistrarAuthOnClassController extends RouteRegistrarAuthFixture {}

/** @internal */
final class RouteRegistrarAuthOnMethodController extends RouteRegistrarAuthFixture
{
    #[Auth]
    public function show(): void {}
}

/** @internal */
#[Auth]
abstract class RouteRegistrarAuthAncestor extends RouteRegistrarAuthFixture {}

/** @internal */
final class RouteRegistrarAuthOnAncestorController extends RouteRegistrarAuthAncestor {}

/** @internal */
#[Auth]
trait RouteRegistrarAuthClassTrait {}

/** @internal */
final class RouteRegistrarAuthInTraitController extends RouteRegistrarAuthFixture
{
    use RouteRegistrarAuthClassTrait;
}

/** @internal */
trait RouteRegistrarAuthMethodTrait
{
    #[Auth(capabilities: ['edit_posts'])]
    public function update(): void {}
}

/** @internal */
final class RouteRegistrarAuthOnTraitMethodController extends RouteRegistrarAuthFixture
{
    use RouteRegistrarAuthMethodTrait;
}
