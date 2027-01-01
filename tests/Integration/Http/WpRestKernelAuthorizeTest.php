<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Http;

use Middag\WordPress\Http\WpRequestId;
use Middag\WordPress\Http\WpRestKernel;
use Middag\WordPress\Tests\Integration\Http\Fixture\Rest\ItemsController;
use PHPUnit\Framework\Attributes\Test;
use WP_Error;
use WP_REST_Request;

/**
 * WP-008, rules 16 and 17, on a real WordPress: the permission callback is
 * the gate, maps its outcome, never throws, has no side effect, and decides
 * `OPTIONS` and the `Allow` header like any other method.
 *
 * @internal
 */
final class WpRestKernelAuthorizeTest extends RestFixtureTestCase
{
    #[Test]
    public function grantedIsTrue(): void
    {
        $this->as('viewer');

        self::assertTrue($this->permission('GET', '/items/(?P<id>\d+)', new WP_REST_Request('GET', self::NS . '/items/5')));
        self::assertSame(200, $this->dispatch('GET', '/items/5')->get_status());
    }

    #[Test]
    public function loginRequiredIs401Unauthorized(): void
    {
        $response = $this->dispatch('GET', '/items/5');

        self::assertSame(401, $response->get_status());
        self::assertSame('unauthorized', $this->code($response));
        self::assertSame(['success' => false, 'error' => 'unauthorized', 'message' => 'Unauthorized', 'request' => WpRequestId::current()], $response->get_data(), 'the envelope of the kernel, and nothing else');
        self::assertSame([], ItemsController::$ran);
    }

    #[Test]
    public function capabilityDeniedIs403Forbidden(): void
    {
        $this->as('subscriber');
        $response = $this->dispatch('GET', '/items/5');

        self::assertSame(403, $response->get_status());
        self::assertSame('forbidden', $this->code($response));
        self::assertSame([], ItemsController::$ran);
    }

    #[Test]
    public function csrfRejectedIs403CsrfTokenMismatch(): void
    {
        $this->as('editor');

        foreach ([[], ['X-WP-Nonce' => 'forged'], ['X-WP-Nonce' => wp_create_nonce('rest-fixture:middag')], [...$this->nonce(), 'Origin' => 'https://evil.example.test']] as $index => $headers) {
            $response = $this->dispatch('POST', '/items', $headers, ['name' => 'x']);

            self::assertSame(403, $response->get_status(), (string) $index);
            self::assertSame('csrf_token_mismatch', $this->code($response), (string) $index);
            self::assertSame(['success' => false, 'error' => 'csrf_token_mismatch', 'message' => 'Forbidden', 'request' => WpRequestId::current()], $response->get_data());
        }

        self::assertSame([], ItemsController::$ran);
        self::assertSame(200, $this->dispatch('POST', '/items', $this->nonce(), ['name' => 'x'])->get_status());
    }

    #[Test]
    public function aFormOverTheLimitOfPhpIsA413AndNotAMissingToken(): void
    {
        $this->as('editor');
        $limit = ini_parse_quantity((string) \ini_get('post_max_size'));

        foreach ([[$limit + 1, 413], [$limit, 403]] as [$length, $status]) {
            self::assertSame($status, $this->dispatch('POST', '/items', ['Content-Type' => 'application/x-www-form-urlencoded', 'Content-Length' => (string) $length])->get_status());
        }

        self::assertSame([], ItemsController::$ran);
    }

    #[Test]
    public function unauthorizedCarriesTheChallenge(): void
    {
        self::assertSame(WpRestKernel::CHALLENGE, $this->dispatch('GET', '/items/5')->get_headers()['WWW-Authenticate'] ?? null);

        $this->as('subscriber');
        self::assertArrayNotHasKey('WWW-Authenticate', $this->dispatch('GET', '/items/5')->get_headers());
    }

    #[Test]
    public function aThrowableDeniesAndIsLogged(): void
    {
        $this->as('viewer');
        $before = \count($this->logger()->records);
        // The request cannot be converted: the stored home option is unusable.
        $broken = static fn (): string => 'not a url';
        add_filter('pre_option_home', $broken);

        try {
            $response = $this->dispatch('GET', '/items/5');
        } finally {
            remove_filter('pre_option_home', $broken);
        }

        self::assertSame(403, $response->get_status());
        self::assertSame('forbidden', $this->code($response));
        self::assertSame([], ItemsController::$ran);
        $this->assertLoggedAtCritical($before);
    }

    #[Test]
    public function anUnlistedHostErrorCodeIsALogged403(): void
    {
        $this->as('viewer');
        $before = \count($this->logger()->records);
        // A host error code outside the closed list: an unknown host state.
        $GLOBALS['wp_rest_application_password_status'] = new WP_Error('acme_token_revoked', 'Revoked.');

        $response = $this->dispatch('GET', '/items/5');

        self::assertSame(403, $response->get_status());
        self::assertSame('forbidden', $this->code($response));
        self::assertSame([], ItemsController::$ran);
        $this->assertLoggedAtCritical($before);

        // A code of the closed list is "not authenticated", not a failure.
        $GLOBALS['wp_rest_application_password_status'] = new WP_Error('incorrect_password', 'No.');
        self::assertSame(401, $this->dispatch('GET', '/items/5')->get_status());
    }

    #[Test]
    public function aPluginAuthenticationErrorReachesTheGateThroughTheHook(): void
    {
        $this->as('viewer');
        $before = \count($this->logger()->records);
        $code = 'acme_sso_revoked';
        // Another plugin refuses the request on `rest_authentication_errors`,
        // the way `serve_request()` asks before any dispatch.
        $plugin = static function (mixed $result) use (&$code): mixed {
            return $result ?? new WP_Error($code, 'Refused by another plugin.');
        };
        add_filter('rest_authentication_errors', $plugin, 10);

        try {
            $recorded = rest_get_server()->check_authentication();
            self::assertInstanceOf(WP_Error::class, $recorded);
            self::assertSame('acme_sso_revoked', $recorded->get_error_code());

            $response = $this->dispatch('GET', '/items/5');

            self::assertSame(403, $response->get_status());
            self::assertSame('forbidden', $this->code($response));
            self::assertSame([], ItemsController::$ran);
            $this->assertLoggedAtCritical($before);

            // A code of the closed list recorded by the hook is "not authenticated".
            $code = 'rest_cookie_invalid_nonce';
            rest_get_server()->check_authentication();
            self::assertSame(401, $this->dispatch('GET', '/items/5')->get_status());
            self::assertSame([], ItemsController::$ran);
        } finally {
            remove_filter('rest_authentication_errors', $plugin, 10);
            // The next request records no error.
            self::assertNotInstanceOf(WP_Error::class, rest_get_server()->check_authentication());
        }

        self::assertSame(200, $this->dispatch('GET', '/items/5')->get_status());
    }

    #[Test]
    public function theCallbackIsSideEffectFreeAndRepeatable(): void
    {
        global $wp_filter;

        $request = new WP_REST_Request('POST', self::NS . '/items');

        foreach (['nobody' => 'unauthorized', 'subscriber' => 'forbidden', 'editor' => 'csrf_token_mismatch'] as $user => $code) {
            $this->as($user);
            $filters = array_map(static fn ($hook): int => \count($hook->callbacks, COUNT_RECURSIVE), $wp_filter);
            $records = \count($this->logger()->records);
            $first = $this->permission('POST', '/items', $request);

            for ($i = 0; $i < 4; ++$i) {
                self::assertEquals($first, $this->permission('POST', '/items', $request), $user);
                self::assertEquals($first, $this->permission('POST', '/items', new WP_REST_Request('POST', self::NS . '/items')), $user);
            }

            self::assertInstanceOf(WP_Error::class, $first);
            self::assertSame($code, $first->get_error_code());
            self::assertSame($filters, array_map(static fn ($hook): int => \count($hook->callbacks, COUNT_RECURSIVE), $wp_filter), $user);
            self::assertSame($records, \count($this->logger()->records), $user);
            self::assertSame($user === 'nobody' ? 0 : self::$users[$user], get_current_user_id());
        }

        self::assertSame([], ItemsController::$ran);
    }

    #[Test]
    public function optionsIsNotABypass(): void
    {
        foreach (['nobody', 'subscriber'] as $user) {
            $this->as($user);

            $permission = $this->permission('GET', '/items/(?P<id>\d+)', new WP_REST_Request('OPTIONS', self::NS . '/items/5'));
            self::assertInstanceOf(WP_Error::class, $permission, $user);

            $response = $this->dispatch('OPTIONS', '/items/5');
            self::assertArrayNotHasKey('Allow', $response->get_headers(), $user);
        }

        self::assertSame([], ItemsController::$ran);
    }

    #[Test]
    public function theAllowHeaderListsOnlyGrantedMethods(): void
    {
        $this->as('viewer');
        self::assertSame('GET', $this->dispatch('OPTIONS', '/items/5')->get_headers()['Allow'] ?? null);
        self::assertSame('GET', $this->dispatch('GET', '/items/5')->get_headers()['Allow'] ?? null);

        $this->as('editor');
        self::assertSame('GET, DELETE', $this->dispatch('OPTIONS', '/items/5')->get_headers()['Allow'] ?? null);
        self::assertSame(['show'], ItemsController::$ran);
    }

    private function assertLoggedAtCritical(int $before): void
    {
        $records = \array_slice($this->logger()->records, $before);
        self::assertContains('critical', array_column($records, 'level'));
        self::assertStringContainsString('REST permission check failed', implode("\n", array_column($records, 'message')));
    }

    /**
     * The permission callback WordPress holds for one method of a route.
     */
    private function permission(string $method, string $path, WP_REST_Request $request): mixed
    {
        foreach (rest_get_server()->get_routes('rest-fixture/v1')[self::NS . $path] as $endpoint) {
            if (!empty($endpoint['methods'][$method])) {
                return \call_user_func($endpoint['permission_callback'], $request);
            }
        }

        self::fail(sprintf('No %s endpoint on %s.', $method, $path));
    }
}
