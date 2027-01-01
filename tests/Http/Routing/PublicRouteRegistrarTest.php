<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Http\Routing;

use InvalidArgumentException;
use LogicException;
use Middag\WordPress\Admin\AdminRouteRegistrar;
use Middag\WordPress\Admin\MenuPage;
use Middag\WordPress\Http\Routing\PublicRouteRegistrar;
use Middag\WordPress\Http\Routing\WpRouter;
use Middag\WordPress\Tests\Http\RecordingEmitter;
use Middag\WordPress\Tests\Http\TerminateSignal;
use Middag\WordPress\Tests\Runtime\Fixture\Front\OrdersController;
use Middag\WordPress\Tests\Runtime\Fixture\FrontKernel;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;
use ReflectionNamedType;
use Symfony\Component\HttpFoundation\Response;
use WP;

/**
 * WP-008 rules 20 to 22: the front entry. A route has the router surface's
 * shape and is bound at boot; WordPress's rewrite rule is only the trigger,
 * the route is the one whose rule WordPress matched and whose name the exact
 * query variable key carries in that rule's query, never a query variable
 * of the request; Symfony takes the captures and the methods; the kernel's
 * gate decides the access the action declares.
 *
 * @internal
 */
final class PublicRouteRegistrarTest extends FrontEntryTestCase
{
    #[Test]
    public function signatureFollowsTheRouterSurface(): void
    {
        $surface = (new ReflectionMethod(WpRouter::class, 'register'))->getParameters();
        $front = (new ReflectionMethod(PublicRouteRegistrar::class, 'addRoute'))->getParameters();

        self::assertCount(\count($surface), $front);

        foreach ($surface as $index => $parameter) {
            $type = $front[$index]->getType();
            $expected = $parameter->getType();
            self::assertSame($parameter->getName(), $front[$index]->getName());
            self::assertInstanceOf(ReflectionNamedType::class, $type);
            self::assertInstanceOf(ReflectionNamedType::class, $expected);
            self::assertSame($expected->getName(), $type->getName());
            // Unlike the router, the front registrar takes no default: the
            // methods are always declared.
            self::assertFalse($front[$index]->isOptional());
        }
    }

    #[Test]
    public function anEmptyMethodListIsRefused(): void
    {
        FrontKernel::$routes = static function (PublicRouteRegistrar $public): void {
            $public->addRoute('hello', '/hello', OrdersController::class, 'hello', [], []);
        };

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('"hello" declares no method');

        $this->boot();
    }

    #[Test]
    public function aRouteAfterRegisterIsRefused(): void
    {
        $this->boot();

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('after register()');

        $this->registrar()->addRoute('late', '/late', OrdersController::class, 'hello', [], ['GET']);
    }

    #[Test]
    public function registerRunsOnce(): void
    {
        $this->boot();

        $this->expectException(LogicException::class);

        $this->registrar()->register();
    }

    #[Test]
    public function aLoginOnlyActionIsRefused(): void
    {
        FrontKernel::$routes = static function (PublicRouteRegistrar $public): void {
            $public->addRoute('undeclared', '/undeclared', OrdersController::class, 'undeclared', [], ['GET']);
        };

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('"undeclared" (' . OrdersController::class . '::undeclared()) requires login and declares no capability');

        $this->boot();
    }

    #[Test]
    public function onlyAPublicInstanceMethodIsAnAction(): void
    {
        foreach (['__construct', 'missing'] as $method) {
            $this->resetPlugin();
            FrontKernel::$routes = static function (PublicRouteRegistrar $public) use ($method): void {
                $public->addRoute('x', '/x', OrdersController::class, $method, [], ['GET']);
            };

            try {
                $this->boot();
                self::fail(sprintf('The method %s was accepted as an action.', $method));
            } catch (LogicException $logicException) {
                self::assertStringContainsString('"x" (' . OrdersController::class . '::' . $method . '())', $logicException->getMessage());
            }
        }
    }

    #[Test]
    public function aNameTheRouterHoldsIsRefused(): void
    {
        FrontKernel::$routes = static function (PublicRouteRegistrar $public): void {
            $public->addRoute('hello', '/hello', OrdersController::class, 'hello', [], ['GET']);
            $public->addRoute('hello', '/other', OrdersController::class, 'hello', [], ['GET']);
        };

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('already holds a route named "hello"');

        $this->boot();
    }

    #[Test]
    public function aSecondRouteOnTheSameRuleIsRefused(): void
    {
        // WordPress keeps one rewrite rule per regex: the later route would
        // replace the earlier one, which could never be reached.
        FrontKernel::$routes = static function (PublicRouteRegistrar $public): void {
            $public->addRoute('hello_get', '/hello', OrdersController::class, 'hello', [], ['GET']);
            $public->addRoute('hello_post', '/hello', OrdersController::class, 'hello', [], ['POST']);
        };

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('"hello_post" has the rewrite rule of the front route "hello_get"');

        $this->boot();
    }

    #[Test]
    public function aPathARuleCannotCarryIsRefused(): void
    {
        foreach (['/' => 'root path', '/hello/' => 'ends with a slash', '/page/{n?1}' => 'optional capture', '/a b' => null] as $path => $message) {
            $this->resetPlugin();
            FrontKernel::$routes = static function (PublicRouteRegistrar $public) use ($path): void {
                $public->addRoute('p', $path, OrdersController::class, 'hello', [], ['GET']);
            };

            if ($message === null) {
                $this->boot();
                self::assertSame(['p' => '^a b/?$'], $this->registrar()->getRegisteredRoutes());

                continue;
            }

            try {
                $this->boot();
                self::fail(sprintf('The path %s was accepted.', $path));
            } catch (InvalidArgumentException $invalidArgumentException) {
                self::assertStringContainsString($message, $invalidArgumentException->getMessage());
            }
        }
    }

    #[Test]
    public function registerAddsOneRuleDerivedFromThePathAndTheRequirements(): void
    {
        FrontKernel::$routes = static function (PublicRouteRegistrar $public): void {
            FrontKernel::addRoutes($public);
            $public->addRoute('hash', '/tag/{tag}', OrdersController::class, 'hello', ['tag' => '[a-z#]+'], ['GET']);
        };
        $this->boot();

        self::assertSame([
            ['regex' => '^orders/(?:\d+)/?$', 'query' => 'index.php?front_fixture_route=order', 'after' => 'top'],
            ['regex' => '^hello/?$', 'query' => 'index.php?front_fixture_route=hello', 'after' => 'top'],
            ['regex' => '^hello/submit/?$', 'query' => 'index.php?front_fixture_route=submit', 'after' => 'top'],
            ['regex' => '^hooks/(?:[a-z]+)/?$', 'query' => 'index.php?front_fixture_route=webhook', 'after' => 'top'],
            ['regex' => '^tag/(?:[a-z\#]+)/?$', 'query' => 'index.php?front_fixture_route=hash', 'after' => 'top'],
        ], $GLOBALS['__wp_test_rewrite_rules']);
        self::assertSame(['wp_privacy_personal_data_exporters', 'wp_privacy_personal_data_erasers', 'query_vars', 'redirect_canonical'], array_values(array_filter(array_keys($GLOBALS['__wp_test_filters']), static fn (string $hook): bool => !str_starts_with($hook, 'pre_'))));
        self::assertSame(['existing', 'front_fixture_route'], $this->registrar()->registerQueryVar(['existing']));

        // The plugin kernel's handle() is the only front dispatcher.
        self::assertCount(1, $GLOBALS['__wp_test_actions']['template_redirect']);
    }

    #[Test]
    public function capturesComeFromTheSymfonyMatch(): void
    {
        $this->boot();
        $this->logIn('orders.view');
        $this->request('/orders/42');
        $this->templateRedirect();

        self::assertTrue($this->ended);
        self::assertSame(200, $this->emitter()->status);
        self::assertSame('<p>order 42</p>', $this->emitter()->body);
        self::assertSame(['show:42'], OrdersController::$ran);
    }

    #[Test]
    public function aWrongMethodAnswers405(): void
    {
        $this->boot();
        $this->logIn('orders.view');
        $this->request('/orders/42', 'DELETE');
        $this->templateRedirect();

        self::assertTrue($this->ended);
        self::assertSame(405, $this->emitter()->status);
        self::assertSame(['GET'], $this->emitter()->headers['Allow']);
        self::assertSame([], OrdersController::$ran);
    }

    #[Test]
    public function dispatchRequiresTheMatchedRuleAndTheExactQueryVarKey(): void
    {
        $this->boot();
        $this->logIn('orders.view');
        $orders = $this->registrar()->getRegisteredRoutes()['order'];
        $hello = $this->registrar()->getRegisteredRoutes()['hello'];

        // The rule matched but the query of the matched rule names another
        // plugin's variable, a longer or a shorter key, or another route.
        foreach (['other_route=order', 'front_fixture_route2=order', 'xfront_fixture_route=order', 'fixture_route=order', 'front_fixture_route[]=order', 'front_fixture_route=hello'] as $query) {
            $this->serve('/orders/42', $orders, $query);
            self::assertFalse($this->ended, $query);
        }

        // The key names the route, but WordPress matched another rule.
        foreach ([$hello, '^orders/(\d+)/?$', '', '^orders/(?:\d+)/?$x'] as $rule) {
            $this->serve('/orders/42', $rule, 'front_fixture_route=order');
            self::assertFalse($this->ended, $rule);
        }

        self::assertSame([], OrdersController::$ran);
        self::assertNull($this->emitter()->status);

        // The rule and the exact key: the route runs.
        $this->serve('/orders/42', $orders, 'front_fixture_route=order');
        self::assertTrue($this->ended);
        self::assertSame(['show:42'], OrdersController::$ran);
    }

    #[Test]
    public function aQueryVarCannotForceARoute(): void
    {
        $this->boot();
        $this->logIn('orders.view');

        // No rule of the plugin matched: a query or a body variable that
        // names a route selects nothing.
        $this->request('/sample-page', 'GET', ['front_fixture_route' => 'order', 'id' => '1']);
        self::assertSame('order', get_query_var('front_fixture_route'));
        $this->templateRedirect();
        $this->request('/sample-page', 'POST', [], ['front_fixture_route' => 'hello']);
        $this->templateRedirect();

        self::assertFalse($this->ended);
        self::assertNull($this->emitter()->status);
        self::assertSame([], OrdersController::$ran);

        // The rule of /hello matched: a variable that names another route
        // does not change the route WordPress matched.
        $this->request('/hello', 'GET', ['front_fixture_route' => 'order']);
        $this->templateRedirect();

        self::assertSame(['hello'], OrdersController::$ran);
    }

    #[Test]
    public function aQueryVarCannotOverrideACapture(): void
    {
        $this->boot();
        $this->logIn('orders.view');
        $this->request('/orders/42', 'GET', ['id' => '99', 'front_fixture_route' => 'order']);
        $this->templateRedirect();

        self::assertSame(['show:42'], OrdersController::$ran);
    }

    #[Test]
    public function theKernelRunsOnlyTheFrontRouteWordPressMatched(): void
    {
        // A route of the router that is not a front route, on the same path
        // and listed first, with an action that declares nothing: the
        // kernel's own matcher would pick it.
        FrontKernel::$routes = static function (PublicRouteRegistrar $public): void {
            $router = FrontKernel::get(WpRouter::class);
            self::assertInstanceOf(WpRouter::class, $router);
            $router->register('shadow', '/hello', OrdersController::class, 'undeclared');
            FrontKernel::addRoutes($public);
        };
        $this->boot();
        $this->logIn();
        $this->request('/hello');
        $this->templateRedirect();

        self::assertSame(['hello'], OrdersController::$ran);
    }

    #[Test]
    public function aLaterRouteOfTheSameNameIsNeverServedFromTheFrontUrl(): void
    {
        $this->boot();

        // After the front routes, the plugin loads a route of the same name
        // into the router (as an admin route), whose action declares no
        // capability and relies on the page capability the admin entry adds.
        $router = FrontKernel::get(WpRouter::class);
        self::assertInstanceOf(WpRouter::class, $router);
        $router->register('order', '/orders/{id}', OrdersController::class, 'undeclared');

        $this->logIn();
        $this->request('/orders/42', 'GET', [], [], ['HTTP_ACCEPT' => 'application/json']);
        $this->templateRedirect();

        // The front entry serves the route addRoute() stored: its action
        // requires orders.view, which the user does not hold.
        self::assertTrue($this->ended);
        self::assertSame(403, $this->emitter()->status);
        self::assertSame([], OrdersController::$ran);
    }

    #[Test]
    public function undeclaredRequiresLoginAndOptOutIsPublic(): void
    {
        $this->boot();

        $this->request('/hello');
        $this->templateRedirect();
        self::assertSame(200, $this->emitter()->status);
        self::assertSame(['hello'], $this->emitter()->headers['X-Front']);

        $this->rebootAnd('/orders/42', ['HTTP_ACCEPT' => 'application/json']);
        self::assertSame(401, $this->emitter()->status);
        self::assertStringContainsString('unauthorized', $this->emitter()->body);

        $this->logIn();
        $this->rebootAnd('/orders/42', ['HTTP_ACCEPT' => 'application/json']);
        self::assertSame(403, $this->emitter()->status);
        self::assertStringContainsString('forbidden', $this->emitter()->body);

        self::assertSame(['hello'], OrdersController::$ran);
    }

    #[Test]
    public function theEntryHandlesOneRequestOnce(): void
    {
        $this->boot();
        $this->request('/hello');
        $this->templateRedirect();
        $this->ended = false;
        $this->templateRedirect();

        self::assertFalse($this->ended);
        self::assertSame(['hello'], OrdersController::$ran);
    }

    #[Test]
    public function theAdminEntryNeverServesAFrontRoute(): void
    {
        $this->boot();
        $this->logIn('orders.view');

        $admin = FrontKernel::get(AdminRouteRegistrar::class);
        self::assertInstanceOf(AdminRouteRegistrar::class, $admin);
        $admin->register(new MenuPage('Front', 'Front', 'orders.view', routeBase: '/'), []);

        $GLOBALS['pagenow'] = 'admin.php';
        $_GET = ['page' => FrontKernel::COMPONENT, 'route' => '/orders/42'];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/wp-admin/admin.php?' . http_build_query($_GET);

        try {
            $admin->handleEarlyRequest();
        } catch (TerminateSignal) {
            // The 404 ends the request.
        } finally {
            unset($GLOBALS['pagenow']);
        }

        $emitter = FrontKernel::get(self::ADMIN_EMITTER_ID);
        self::assertInstanceOf(RecordingEmitter::class, $emitter);
        self::assertSame(Response::HTTP_NOT_FOUND, $emitter->status);
        self::assertSame([], OrdersController::$ran);
    }

    /**
     * Serve one request whose rule matching WordPress left as given.
     */
    private function serve(string $path, string $rule, string $query): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = $path;
        $wp = new WP();
        $wp->request = trim($path, '/');
        $wp->matched_rule = $rule;
        $wp->matched_query = $query;
        $GLOBALS['wp'] = $wp;
        $this->ended = false;
        $this->templateRedirect();
    }

    /**
     * @param array<string, string> $server
     */
    private function rebootAnd(string $path, array $server = []): void
    {
        $this->resetPlugin();
        $this->boot();
        $this->request($path, 'GET', [], [], $server);
        $this->templateRedirect();
    }
}
