<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Http\DependencyInjection;

use LogicException;
use Middag\Framework\Http\Attribute\Auth;
use Middag\Framework\Http\Auth\CapabilityRequirement;
use Middag\Framework\Http\HttpKernelFactory;
use Middag\Framework\Http\Security\AccessGate;
use Middag\Framework\Http\Security\AccessOutcome;
use Middag\Framework\Http\Security\AccessRequirements;
use Middag\Framework\Http\Security\AccessSource;
use Middag\Framework\Kernel\Container\HostVisibilityPass;
use Middag\WordPress\Admin\AdminRouteRegistrar;
use Middag\WordPress\Exception\KernelBootException;
use Middag\WordPress\Http\Contract\RestControllerInterface;
use Middag\WordPress\Http\DependencyInjection\WpAccessPass;
use Middag\WordPress\Http\Routing\RestRoute;
use Middag\WordPress\Runtime\WpBootstrap;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Tests\Runtime\Fixture\AccessPortsKernel;
use Middag\WordPress\Tests\Runtime\Fixture\AdminKernel;
use Middag\WordPress\Tests\Security\Fixture\CallbackActions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\DoesNotPerformAssertions;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * WP-008, rule 4: a REST route that requires login and declares no
 * capability fails the compile, naming the route, the controller and the
 * action.
 *
 * @internal
 */
#[CoversClass(WpAccessPass::class)]
final class WpAccessPassTest extends TestCase
{
    protected function tearDown(): void
    {
        WpKernel::resetAll();
        AccessPortsKernel::$change = null;
    }

    /**
     * @param class-string $controller
     */
    #[Test]
    #[DataProvider('loginOnlyRoutes')]
    public function aLoginOnlyRouteFailsTheCompile(string $controller, string $action, string $route): void
    {
        try {
            (new WpAccessPass())->process($this->container($controller));
            self::fail(sprintf('%s::%s() compiled.', $controller, $action));
        } catch (LogicException $logicException) {
            self::assertStringContainsString(sprintf('%s::%s()', $controller, $action), $logicException->getMessage());
            self::assertStringContainsString($route, $logicException->getMessage());
            self::assertStringContainsString('declares no capability', $logicException->getMessage());
        }
    }

    /**
     * @return iterable<string, array{class-string, string, string}>
     */
    public static function loginOnlyRoutes(): iterable
    {
        yield 'attribute route without #[Auth]' => [UndeclaredAttributeController::class, 'show', '"/items/{id}"'];

        yield 'attribute route with #[Auth] and no capability' => [LoginOnlyAttributeController::class, 'show', '"/me"'];

        yield 'listed route without #[Auth]' => [UndeclaredListedController::class, 'index', 'listed by'];

        yield 'opt-out inherited from an ancestor' => [InheritedOptOutController::class, 'show', '"/inherited"'];

        yield 'listed static action without #[Auth]' => [StaticListedController::class, 'wipe', 'listed by'];

        yield 'listed static action with #[Auth] and no capability' => [StaticLoginOnlyListedController::class, 'peek', 'listed by'];

        yield 'attribute route on a static action' => [StaticAttributeController::class, 'peek', '"/probe-static"'];

        yield 'attribute route on an action named routes' => [RoutesNamedAttributeController::class, 'routes', '"/routes"'];
    }

    #[Test]
    #[DoesNotPerformAssertions]
    public function aPublicOrCapabilityRouteCompiles(): void
    {
        $container = $this->container(DeclaredController::class);
        (new WpAccessPass())->process($container);
    }

    #[Test]
    #[DoesNotPerformAssertions]
    public function aControllerOutsideTheRestTagIsNotRead(): void
    {
        $container = new ContainerBuilder();
        $container->register(UndeclaredAttributeController::class, UndeclaredAttributeController::class)->addTag('controller.service_arguments');

        (new WpAccessPass())->process($container);
    }

    #[Test]
    public function thePageRequirementCountsForAnAdminRoute(): void
    {
        // The admin fixture's controller has routes without #[Auth]: its
        // page carries a capability, so the plugin boots.
        AdminKernel::init();
        self::assertNotNull(AdminKernel::container());

        // At run time the admin entry joins the page's capability to the
        // undeclared route: a logged-in user without it gets 403.
        $GLOBALS['__wp_test_did_action'] = ['init' => 1];
        $GLOBALS['__wp_test_options'] = ['home' => 'https://example.test', 'siteurl' => 'https://example.test'];
        $GLOBALS['__wp_test_logged_in'] = true;
        $GLOBALS['__wp_test_user_id'] = 7;
        $GLOBALS['__wp_test_caps'] = [];

        try {
            $entry = AdminKernel::get(AdminRouteRegistrar::class);
            self::assertInstanceOf(AdminRouteRegistrar::class, $entry);
            $gate = AdminKernel::get(HttpKernelFactory::ACCESS_GATE_ID);
            self::assertInstanceOf(AccessGate::class, $gate);

            $page = new AccessRequirements(true, [CapabilityRequirement::from('things.view')], AccessSource::Declared, false, 'middag');
            self::assertSame(AccessOutcome::CapabilityDenied, $gate->decide($page, Request::create('https://example.test/things/open')));
        } finally {
            unset($GLOBALS['__wp_test_did_action'], $GLOBALS['__wp_test_options'], $GLOBALS['__wp_test_logged_in'], $GLOBALS['__wp_test_user_id'], $GLOBALS['__wp_test_caps']);
        }
    }

    #[Test]
    public function theBootOfAPluginWithALoginOnlyRestRouteFails(): void
    {
        AccessPortsKernel::$change = static function (ContainerBuilder $builder): void {
            $builder->register(LoginOnlyAttributeController::class, LoginOnlyAttributeController::class)->addTag(WpBootstrap::REST_CONTROLLER_TAG);
        };
        AccessPortsKernel::init();

        try {
            AccessPortsKernel::container();
            self::fail('A login-only REST route booted.');
        } catch (KernelBootException $kernelBootException) {
            self::assertStringContainsString(LoginOnlyAttributeController::class . '::show()', (string) $kernelBootException->getPrevious()?->getMessage());
        }
    }

    #[Test]
    public function theBootOfAPluginWithAStaticLoginOnlyRestActionFails(): void
    {
        AccessPortsKernel::$change = static function (ContainerBuilder $builder): void {
            $builder->register(StaticLoginOnlyListedController::class, StaticLoginOnlyListedController::class)->addTag(WpBootstrap::REST_CONTROLLER_TAG);
        };
        AccessPortsKernel::init();

        try {
            AccessPortsKernel::container();
            self::fail('A static login-only REST action booted.');
        } catch (KernelBootException $kernelBootException) {
            self::assertStringContainsString(StaticLoginOnlyListedController::class . '::peek()', (string) $kernelBootException->getPrevious()?->getMessage());
        }
    }

    /**
     * @param class-string $controller
     */
    #[Test]
    public function aLoginOnlyCallbackActionFailsTheCompile(): void
    {
        foreach ([CallbackActions::class => 'loginOnly', ClassLevelLoginOnlyCallbacks::class => 'purge'] as $class => $action) {
            $container = new ContainerBuilder();
            $container->register($class, $class)->addTag(HostVisibilityPass::HOST_ENTRY_TAG);

            try {
                (new WpAccessPass())->process($container);
                self::fail(sprintf('%s::%s() compiled.', $class, $action));
            } catch (LogicException $logicException) {
                self::assertStringContainsString(sprintf('The callback action %s::%s() requires login and declares no capability', $class, $action), $logicException->getMessage());
            }
        }
    }

    #[Test]
    #[DoesNotPerformAssertions]
    public function aSystemCallbackClassWithoutAuthIsNotRead(): void
    {
        // A task service read by id carries no #[Auth]: a system callback,
        // which reads no request input, is not a user-callback action. A
        // #[Route] action of a host entry is decided by its surface.
        $container = new ContainerBuilder();
        $container->register(SystemCallbacks::class, SystemCallbacks::class)->addTag(HostVisibilityPass::HOST_ENTRY_TAG);
        $container->register(RoutedHostEntry::class, RoutedHostEntry::class)->addTag(HostVisibilityPass::HOST_ENTRY_TAG);
        $container->register(DeclaredCallbacks::class, DeclaredCallbacks::class)->addTag(HostVisibilityPass::HOST_ENTRY_TAG);

        (new WpAccessPass())->process($container);
    }

    private function container(string $controller): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->register($controller, $controller)->addTag(WpBootstrap::REST_CONTROLLER_TAG);

        return $container;
    }
}

/** @internal */
final class UndeclaredAttributeController
{
    #[Route('/items/{id}', methods: ['GET'])]
    public function show(): void {}
}

/** @internal */
final class LoginOnlyAttributeController
{
    #[Route('/me', methods: ['GET'])]
    #[Auth]
    public function show(): void {}
}

/** @internal */
final class UndeclaredListedController implements RestControllerInterface
{
    public function routes(): array
    {
        return [new RestRoute('/listed', 'GET', 'index')];
    }

    public function index(): void {}
}

/** @internal */
#[Auth(login: false)]
abstract class OpenParentController {}

/** @internal */
final class InheritedOptOutController extends OpenParentController
{
    #[Route('/inherited', methods: ['GET'])]
    public function show(): void {}
}

/** @internal */
final class DeclaredController implements RestControllerInterface
{
    public function routes(): array
    {
        return [new RestRoute('/open', 'GET', 'open'), new RestRoute('/items', 'GET', 'index')];
    }

    #[Auth(login: false)]
    public function open(): void {}

    #[Route('/items', methods: ['GET'])]
    #[Auth(capabilities: ['items.view'])]
    public function index(): void {}
}

/** @internal */
final class StaticListedController implements RestControllerInterface
{
    public function routes(): array
    {
        return [new RestRoute('/wipe', 'POST', 'wipe')];
    }

    public static function wipe(): void {}
}

/** @internal */
final class StaticLoginOnlyListedController implements RestControllerInterface
{
    public function routes(): array
    {
        return [new RestRoute('/peek', 'GET', 'peek')];
    }

    #[Auth]
    public static function peek(): void {}
}

/** @internal */
final class StaticAttributeController
{
    #[Route('/probe-static', methods: ['GET'])]
    #[Auth]
    public static function peek(): void {}
}

/** @internal */
final class RoutesNamedAttributeController
{
    #[Route('/routes', methods: ['GET'])]
    #[Auth]
    public function routes(): void {}
}

/** @internal */
#[Auth]
final class ClassLevelLoginOnlyCallbacks
{
    public function purge(): void {}
}

/** @internal */
final class SystemCallbacks
{
    public function nightlyCleanup(): void {}
}

/** @internal */
final class RoutedHostEntry
{
    #[Route('/admin/things', methods: ['GET'])]
    #[Auth]
    public function index(): void {}
}

/** @internal */
#[Auth(capabilities: ['orders.view'])]
final class DeclaredCallbacks
{
    public function approve(): void {}

    #[Auth(login: false)]
    public function badge(): void {}
}
