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

use Middag\Framework\Http\Attribute\Auth;
use Middag\Framework\Http\EventListener\RouteAccessListener;
use Middag\Framework\Http\HttpKernelFactory;
use Middag\Framework\Http\Security\AccessGate;
use Middag\Framework\Http\Security\AccessOutcome;
use Middag\Framework\Http\Security\AccessRequirementReader;
use Middag\Framework\Http\Security\AccessRequirements;
use Middag\WordPress\Http\WpRequestFactory;
use Middag\WordPress\Http\WpRestKernel;
use Middag\WordPress\Http\WpSurface;
use Middag\WordPress\Runtime\WpAccessCheck;
use Middag\WordPress\Tests\Admin\AdminEntryTestCase;
use Middag\WordPress\Tests\Runtime\Fixture\Admin\ThingsController;
use Middag\WordPress\Tests\Runtime\Fixture\AdminKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use ReflectionProperty;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use WP_Error;

/**
 * WP-004, rule 2: CSRF is on by default for every unsafe method on every
 * surface. Admin pages, front pages, public routes and REST routes are
 * checked by the compiled `AccessGate::decide()` of the plugin, after login
 * and capability, so an anonymous caller gets the login answer and never a
 * CSRF answer; the safe methods are never checked.
 *
 * @internal
 */
#[CoversClass(WpRestKernel::class)]
final class CsrfOnEverySurfaceTest extends AdminEntryTestCase
{
    private const array UNSAFE = ['POST', 'PUT', 'PATCH', 'DELETE'];

    private const array SAFE = ['GET', 'HEAD', 'OPTIONS'];

    /** @var array<string, mixed> */
    private array $server = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->server = $_SERVER;
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->server;
        unset($GLOBALS['__wp_test_serving_rest']);
        parent::tearDown();
    }

    #[Test]
    public function everyUnsafeMethodIsCheckedInTheGate(): void
    {
        $this->boot();
        $write = $this->reader()->forAction(EverySurfaceController::class, 'write');
        $public = $this->reader()->forAction(EverySurfaceController::class, 'publicWrite');

        foreach ($this->surfaces($write, $public) as $label => [$surface, $requirements]) {
            foreach (self::UNSAFE as $method) {
                $case = $label . ' ' . $method;
                $this->grant('things.view');

                // With the capability: the token decides.
                self::assertSame(AccessOutcome::CsrfRejected, $this->decide($requirements, $surface, $method, null), $case . ' without a token');
                self::assertSame(AccessOutcome::CsrfRejected, $this->decide($requirements, $surface, $method, 'forged'), $case . ' with a forged token');
                self::assertSame(AccessOutcome::Granted, $this->decide($requirements, $surface, $method, $this->tokenFor($surface)), $case . ' with the nonce');

                // Without the capability the capability answers first.
                if ($label !== 'public') {
                    $GLOBALS['__wp_test_caps'] = [];
                    self::assertSame(AccessOutcome::CapabilityDenied, $this->decide($requirements, $surface, $method, null), $case . ' without the capability');
                }
            }

            $this->grant('things.view');

            foreach (self::SAFE as $method) {
                self::assertSame(AccessOutcome::Granted, $this->decide($requirements, $surface, $method, null), $label . ' ' . $method . ' is never checked');
            }
        }

        // The REST permission callback asks the same gate, for every unsafe method.
        $rest = AdminKernel::get(WpRestKernel::class);
        self::assertInstanceOf(WpRestKernel::class, $rest);

        foreach (self::UNSAFE as $method) {
            $this->grant('things.view');
            $result = $rest->authorize(EverySurfaceController::class, 'write', $this->restRequest($method, null));
            self::assertInstanceOf(WP_Error::class, $result, $method);
            self::assertSame('csrf_token_mismatch', $result->get_error_code(), $method);
            self::assertTrue($rest->authorize(EverySurfaceController::class, 'write', $this->restRequest($method, wp_create_nonce('wp_rest'))), $method);

            $GLOBALS['__wp_test_caps'] = [];
            $result = $rest->authorize(EverySurfaceController::class, 'write', $this->restRequest($method, null));
            self::assertInstanceOf(WP_Error::class, $result, $method);
            self::assertSame('forbidden', $result->get_error_code(), $method);
        }

        // The admin entry: a POST without the capability is refused for the
        // capability, with it for the token, and only the nonce lets it run.
        $GLOBALS['__wp_test_caps'] = [];
        self::assertSame('forbidden', $this->adminXhr(null));
        $this->grant('things.view');
        self::assertSame('csrf_token_mismatch', $this->adminXhr(null));
        self::assertSame([], ThingsController::$ran);
        $this->adminXhr($this->nonce());
        self::assertSame(['store'], ThingsController::$ran);
    }

    #[Test]
    public function anAnonymousCallerGetsLoginRequiredNotCsrf(): void
    {
        $this->boot();
        $GLOBALS['__wp_test_logged_in'] = false;
        $GLOBALS['__wp_test_user_id'] = 0;
        $write = $this->reader()->forAction(EverySurfaceController::class, 'write');
        $public = $this->reader()->forAction(EverySurfaceController::class, 'publicWrite');

        foreach ([WpSurface::Admin, WpSurface::Front, WpSurface::Rest] as $surface) {
            foreach (self::UNSAFE as $method) {
                // No token, a forged one, and a foreign origin: still the login answer.
                self::assertSame(AccessOutcome::LoginRequired, $this->decide($write, $surface, $method, null), $surface->value . ' ' . $method);
                self::assertSame(AccessOutcome::LoginRequired, $this->decide($write, $surface, $method, 'forged', 'https://evil.example.test'), $surface->value . ' ' . $method . ' from another origin');
            }
        }

        // A public route asks no login, so the token answers there.
        foreach (self::UNSAFE as $method) {
            self::assertSame(AccessOutcome::CsrfRejected, $this->decide($public, WpSurface::Front, $method, null), 'public ' . $method);
        }

        // The REST permission callback: 401 unauthorized for every unsafe method.
        $rest = AdminKernel::get(WpRestKernel::class);
        self::assertInstanceOf(WpRestKernel::class, $rest);

        foreach (self::UNSAFE as $method) {
            $result = $rest->authorize(EverySurfaceController::class, 'write', $this->restRequest($method, null));
            self::assertInstanceOf(WP_Error::class, $result, $method);
            self::assertSame('unauthorized', $result->get_error_code(), $method);
            self::assertSame(['status' => 401, 'error' => 'unauthorized'], $result->get_error_data(), $method);
        }

        // The admin entry and the kernel's listener on a front request.
        self::assertSame('unauthorized', $this->adminXhr(null));

        $kernel = AdminKernel::get(HttpKernelFactory::KERNEL_ID);
        self::assertInstanceOf(HttpKernelInterface::class, $kernel);
        $front = Request::create('https://example.test/things', 'POST', ['name' => 'x'], server: ['HTTP_ACCEPT' => 'application/json', 'HTTP_ORIGIN' => 'https://evil.example.test']);
        $front->attributes->set(WpRequestFactory::SURFACE_ATTRIBUTE, WpSurface::Front->value);

        $response = $kernel->handle($front);
        self::assertSame(401, $response->getStatusCode());
        self::assertSame('unauthorized', json_decode((string) $response->getContent(), true)['error'] ?? null);

        self::assertSame([], ThingsController::$ran);
    }

    /**
     * The surfaces and the requirement each is decided with.
     *
     * @return array<string, array{0: WpSurface, 1: AccessRequirements}>
     */
    private function surfaces(AccessRequirements $write, AccessRequirements $public): array
    {
        return [
            'admin' => [WpSurface::Admin, $write],
            'front' => [WpSurface::Front, $write],
            'public' => [WpSurface::Front, $public],
            'rest' => [WpSurface::Rest, $write],
        ];
    }

    /**
     * The plugin's compiled gate on a request of the surface, built by the
     * factory from the superglobals, with the token in `X-WP-Nonce`.
     */
    private function decide(AccessRequirements $requirements, WpSurface $surface, string $method, ?string $token, string $origin = 'https://example.test'): AccessOutcome
    {
        $GLOBALS['__wp_test_serving_rest'] = $surface === WpSurface::Rest;
        $_GET = [];
        $_POST = [];
        $_SERVER = [
            ...$this->server,
            'REQUEST_METHOD' => $method,
            'REQUEST_URI' => $surface === WpSurface::Rest ? '/wp-json/admin-fixture/v1/things' : '/things',
            'HTTP_ORIGIN' => $origin,
        ];

        if ($token !== null) {
            $_SERVER['HTTP_X_WP_NONCE'] = $token;
        }

        $request = (new WpRequestFactory())->fromGlobals($surface);
        unset($_SERVER['HTTP_X_WP_NONCE'], $_SERVER['HTTP_ORIGIN']);

        return $this->gate()->decide($requirements, $request);
    }

    private function tokenFor(WpSurface $surface): string
    {
        return $surface === WpSurface::Rest ? wp_create_nonce('wp_rest') : $this->nonce();
    }

    private function restRequest(string $method, ?string $nonce): ConfigurableRestRequest
    {
        $GLOBALS['__wp_test_serving_rest'] = true;
        $_SERVER['REQUEST_METHOD'] = $method;
        $request = new ConfigurableRestRequest();
        $request->set_method($method);
        $request->restHeaders = ['origin' => ['https://example.test']];

        if ($nonce !== null) {
            $request->restHeaders['x_wp_nonce'] = [$nonce];
        }

        return $request;
    }

    /**
     * An XHR POST to the admin page `/things` through the admin entry; the
     * error code of its JSON answer, null when it ran.
     */
    private function adminXhr(?string $nonce): ?string
    {
        $this->reboot();
        $_SERVER = $this->server;
        $this->request('admin.php', ['page' => 'admin-fixture-things', 'route' => '/things'], 'POST', $nonce === null ? ['name' => 'x'] : ['name' => 'x', '_wpnonce' => $nonce], ['HTTP_ORIGIN' => 'https://example.test', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        $this->adminInit();

        $body = json_decode($this->emitter()->body, true);

        return \is_array($body) && \is_string($body['error'] ?? null) ? $body['error'] : null;
    }

    private function gate(): AccessGate
    {
        $gate = AdminKernel::get(HttpKernelFactory::ACCESS_GATE_ID);
        self::assertInstanceOf(AccessGate::class, $gate);

        return $gate;
    }

    /**
     * The reader of the kernel's access listener: the plugin's default token id.
     */
    private function reader(): AccessRequirementReader
    {
        $listener = AdminKernel::get(WpAccessCheck::LISTENER_ID);
        self::assertInstanceOf(RouteAccessListener::class, $listener);
        $reader = (new ReflectionProperty(RouteAccessListener::class, 'reader'))->getValue($listener);
        self::assertInstanceOf(AccessRequirementReader::class, $reader);

        return $reader;
    }
}

/**
 * @internal
 */
final class EverySurfaceController
{
    #[Auth(capabilities: ['things.view'])]
    public function write(): void {}

    #[Auth(login: false)]
    public function publicWrite(): void {}
}
