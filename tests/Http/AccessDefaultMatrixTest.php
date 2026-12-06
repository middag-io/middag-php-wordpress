<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Http;

use LogicException;
use Middag\Framework\Http\HttpKernelFactory;
use Middag\Framework\Kernel\Container\HostVisibilityPass;
use Middag\WordPress\Http\Routing\PublicRouteRegistrar;
use Middag\WordPress\Http\WpRequestFactory;
use Middag\WordPress\Http\WpRestKernel;
use Middag\WordPress\Http\WpSurface;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Tests\Admin\AdminEntryTestCase;
use Middag\WordPress\Tests\Runtime\Fixture\Admin\ThingsController;
use Middag\WordPress\Tests\Runtime\Fixture\AdminKernel;
use Middag\WordPress\Tests\Runtime\Fixture\Front\OrdersController;
use Middag\WordPress\Tests\Runtime\Fixture\FrontKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use WP;
use WP_Error;

/**
 * WP-008, rule 4: a route with no `#[Auth]` requires login on every surface:
 * an admin page, a front route (refused at registration, since login is
 * never enough on WordPress, while a declared one answers an anonymous
 * caller 401 through the front entry; the kernel's gate answers 401 for an
 * undeclared action), and a REST route. The REST answer on a real WordPress is proved by
 * `Integration\Http\RestAccessMatrixTest`.
 *
 * @internal
 */
#[CoversClass(WpRestKernel::class)]
#[CoversClass(PublicRouteRegistrar::class)]
final class AccessDefaultMatrixTest extends AdminEntryTestCase
{
    #[Test]
    public function everySurfaceRequiresLoginByDefault(): void
    {
        $GLOBALS['__wp_test_logged_in'] = false;
        $GLOBALS['__wp_test_user_id'] = 0;
        $GLOBALS['__wp_test_did_action'] = ['init' => 1];

        // Public route, through the front entry: an action with no #[Auth]
        // never becomes a front route, and a declared one answers an
        // anonymous caller 401 before its capability is read.
        self::assertSame(['refused', 401], $this->frontColumn());
        WpKernel::resetAll();

        // Page: the admin route `/things/open` declares no #[Auth].
        $this->boot();
        $this->request('admin.php', ['page' => 'admin-fixture-things', 'route' => '/things/open']);
        $this->adminInit();
        self::assertSame(401, $this->emitter()->status);

        // The kernel decides the same undeclared route on a front request.
        $kernel = AdminKernel::get(HttpKernelFactory::KERNEL_ID);
        self::assertInstanceOf(HttpKernelInterface::class, $kernel);
        self::assertSame(401, $kernel->handle($this->front(['HTTP_ACCEPT' => 'application/json']))->getStatusCode());
        $browser = $kernel->handle($this->front());
        self::assertSame(303, $browser->getStatusCode());
        self::assertSame(wp_login_url(), $browser->headers->get('Location'));

        // REST: an action with no #[Auth].
        $rest = RestKernelHarness::kernel()->authorize(UndeclaredRestController::class, 'index', new ConfigurableRestRequest());
        self::assertInstanceOf(WP_Error::class, $rest);
        self::assertSame(['status' => 401, 'error' => 'unauthorized'], $rest->get_error_data());

        self::assertSame([], ThingsController::$ran);

        // Logged in, the front and REST routes that declare nothing open.
        $GLOBALS['__wp_test_logged_in'] = true;
        $GLOBALS['__wp_test_user_id'] = 7;
        self::assertSame(200, $kernel->handle($this->front())->getStatusCode());
        self::assertTrue(RestKernelHarness::kernel()->authorize(UndeclaredRestController::class, 'index', new ConfigurableRestRequest()));
    }

    /**
     * The front column: whether the front entry refuses a route with no
     * `#[Auth]`, and the status an anonymous caller of a declared front
     * route gets from it.
     *
     * @return array{0: string, 1: null|int}
     */
    private function frontColumn(): array
    {
        OrdersController::$ran = [];
        $GLOBALS['__wp_test_rewrite_rules'] = [];
        FrontKernel::$change = static function (ContainerBuilder $builder): void {
            $builder->register('test.front_matrix_emitter', RecordingEmitter::class)->addTag(HostVisibilityPass::HOST_ENTRY_TAG);
            $builder->getDefinition(PublicRouteRegistrar::class)->replaceArgument(5, new Reference('test.front_matrix_emitter'));
        };
        FrontKernel::$routes = static function (PublicRouteRegistrar $public): void {
            $public->addRoute('undeclared', '/undeclared', OrdersController::class, 'undeclared', [], ['GET']);
        };

        try {
            FrontKernel::init();
            $GLOBALS['__wp_test_current_action'] = 'init';
            $refused = 'accepted';

            try {
                do_action('init');
            } catch (LogicException $logicException) {
                $refused = str_contains($logicException->getMessage(), 'requires login and declares no capability') ? 'refused' : $logicException->getMessage();
            }

            WpKernel::resetAll();
            $GLOBALS['__wp_test_actions'] = [];
            FrontKernel::$routes = null;
            FrontKernel::init();
            do_action('init');

            $wp = new WP();
            $wp->request = 'orders/42';
            $wp->matched_rule = '^orders/(?:\d+)/?$';
            $wp->matched_query = 'front_fixture_route=order';
            $GLOBALS['wp'] = $wp;
            $_SERVER['REQUEST_METHOD'] = 'GET';
            $_SERVER['REQUEST_URI'] = '/orders/42';
            $_SERVER['HTTP_ACCEPT'] = 'application/json';
            $GLOBALS['__wp_test_current_action'] = 'template_redirect';

            try {
                do_action('template_redirect');
            } catch (TerminateSignal) {
                // The refusal ends the request.
            }

            $emitter = FrontKernel::get('test.front_matrix_emitter');
            self::assertInstanceOf(RecordingEmitter::class, $emitter);

            return [$refused, $emitter->status];
        } finally {
            FrontKernel::$change = null;
            FrontKernel::$routes = null;
            unset($GLOBALS['wp'], $GLOBALS['__wp_test_rewrite_rules'], $_SERVER['HTTP_ACCEPT']);
            $GLOBALS['__wp_test_actions'] = [];
            self::assertSame([], OrdersController::$ran);
        }
    }

    /**
     * @param array<string, string> $server
     */
    private function front(array $server = []): Request
    {
        $request = Request::create('https://example.test/things/open', 'GET', server: $server);
        $request->attributes->set(WpRequestFactory::SURFACE_ATTRIBUTE, WpSurface::Front->value);

        return $request;
    }
}

/**
 * @internal
 */
final class UndeclaredRestController
{
    public function index(): void {}
}
