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

use Middag\Framework\Http\HttpKernelFactory;
use Middag\WordPress\Http\WpRequestFactory;
use Middag\WordPress\Http\WpRestKernel;
use Middag\WordPress\Http\WpSurface;
use Middag\WordPress\Tests\Admin\AdminEntryTestCase;
use Middag\WordPress\Tests\Runtime\Fixture\Admin\ThingsController;
use Middag\WordPress\Tests\Runtime\Fixture\AdminKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use WP_Error;

/**
 * WP-008, rule 4: a route with no `#[Auth]` requires login on every surface:
 * an admin page, a front route handled by the product's kernel, and a REST
 * route. The REST answer on a real WordPress is proved by
 * `Integration\Http\RestAccessMatrixTest`.
 *
 * @internal
 */
#[CoversClass(WpRestKernel::class)]
final class AccessDefaultMatrixTest extends AdminEntryTestCase
{
    #[Test]
    public function everySurfaceRequiresLoginByDefault(): void
    {
        $GLOBALS['__wp_test_logged_in'] = false;
        $GLOBALS['__wp_test_user_id'] = 0;
        $GLOBALS['__wp_test_did_action'] = ['init' => 1];

        // Page: the admin route `/things/open` declares no #[Auth].
        $this->boot();
        $this->request('admin.php', ['page' => 'admin-fixture-things', 'route' => '/things/open']);
        $this->adminInit();
        self::assertSame(401, $this->emitter()->status);

        // Front: the kernel decides the same undeclared route.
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
