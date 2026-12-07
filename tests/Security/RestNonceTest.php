<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Security;

use Closure;
use Middag\Framework\Http\Attribute\Auth;
use Middag\WordPress\Http\Auth\WpAuthenticator;
use Middag\WordPress\Http\WpRequestFactory;
use Middag\WordPress\Http\WpRestKernel;
use Middag\WordPress\Http\WpSurface;
use Middag\WordPress\Tests\Http\ConfigurableRestRequest;
use Middag\WordPress\Tests\Http\RestKernelHarness;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use WP_Error;

require_once __DIR__ . '/../stubs/wp-request-stubs.php';

/**
 * WP-008, rules 12 to 14: on REST only the authenticator says which request
 * is stateless; nothing the client sends claims it. With the host session
 * storage wired, as the bootstrap wires it (WP-013), a stateless write needs
 * no nonce and still needs the capability; a login cookie, an early user, an
 * anonymous caller and a page request stay cookie-based.
 *
 * @internal
 */
#[CoversClass(WpRestKernel::class)]
#[CoversClass(WpAuthenticator::class)]
final class RestNonceTest extends TestCase
{
    /** @var array<int, mixed> */
    private array $saved = [];

    protected function setUp(): void
    {
        $this->saved = [$_SERVER, $_COOKIE, $_GET, $_POST];
        $GLOBALS['__wp_test_did_action'] = ['init' => 1];
        $GLOBALS['__wp_test_options'] = ['home' => 'https://example.test', 'siteurl' => 'https://example.test'];
        $GLOBALS['__wp_test_serving_rest'] = true;
        $GLOBALS['__wp_test_logged_in'] = true;
        $GLOBALS['__wp_test_user_id'] = 7;
        $GLOBALS['__wp_test_caps'] = ['acme_items_edit' => true];
        $_COOKIE = [];
        $_GET = ['stateless' => '1'];
        $_POST = ['stateless' => '1'];
        $_SERVER = ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/wp-json/acme/v1/items', 'HTTP_AUTHORIZATION' => 'Bearer forged', 'HTTP_X_MIDDAG_STATELESS' => '1', 'HTTP_ORIGIN' => 'https://evil.example.test'];
    }

    protected function tearDown(): void
    {
        [$_SERVER, $_COOKIE, $_GET, $_POST] = $this->saved;
        unset($GLOBALS['__wp_test_did_action'], $GLOBALS['__wp_test_options'], $GLOBALS['__wp_test_serving_rest'], $GLOBALS['__wp_test_logged_in'], $GLOBALS['__wp_test_user_id'], $GLOBALS['__wp_test_caps'], $GLOBALS['__wp_test_app_password'], $GLOBALS['__wp_test_filters']);
    }

    #[Test]
    public function aClientCannotClaimStatelessness(): void
    {
        $authenticator = new WpAuthenticator(new NullLogger());
        $request = $this->claimingRequest();

        // A header, a query key, a body key and a capture that claim
        // statelessness: the authenticator reads none of them, and the
        // write needs the wp_rest nonce.
        self::assertFalse($authenticator->isStateless((new WpRequestFactory(false, $authenticator))->fromRestRequest($request)));

        $result = RestKernelHarness::kernel(authenticator: $authenticator)->authorize(StatelessProbeController::class, 'store', $request);
        self::assertInstanceOf(WP_Error::class, $result);
        self::assertSame('csrf_token_mismatch', $result->get_error_code());

        // What WordPress validated decides: an application password and no
        // login cookie make the same physical request stateless.
        $GLOBALS['__wp_test_app_password'] = 'b2b1c5c0-0000-4000-8000-000000000001';
        $validated = new WpAuthenticator(new NullLogger());
        self::assertTrue($validated->isStateless((new WpRequestFactory(false, $validated))->fromRestRequest($this->claimingRequest())));
    }

    #[Test]
    public function anApplicationPasswordRequestIsStateless(): void
    {
        $this->physical(applicationPassword: true);

        // No nonce, no origin header: the stateless hook accepts the write.
        self::assertTrue($this->authorize($this->restRequest()));

        // Without the host session storage the framework never asks the hook,
        // and the same write needs the nonce: the wiring is what exempts it.
        $this->physical(applicationPassword: true);
        $unwired = RestKernelHarness::kernel(authenticator: new WpAuthenticator(new NullLogger()))->authorize(StatelessProbeController::class, 'store', $this->restRequest());
        self::assertInstanceOf(WP_Error::class, $unwired);
        self::assertSame('csrf_token_mismatch', $unwired->get_error_code());
    }

    #[Test]
    public function aStatelessRequestStillNeedsTheCapability(): void
    {
        $this->physical(applicationPassword: true);
        $GLOBALS['__wp_test_caps'] = [];

        $result = $this->authorize($this->restRequest());
        self::assertInstanceOf(WP_Error::class, $result);
        self::assertSame('forbidden', $result->get_error_code());
        self::assertSame(['status' => 403, 'error' => 'forbidden'], $result->get_error_data());
    }

    #[Test]
    public function aLoginCookieWithAnAuthorizationHeaderNeedsTheNonce(): void
    {
        foreach (['Basic YWRtaW46c2VjcmV0', 'Bearer opaque-token'] as $authorization) {
            $this->physical(applicationPassword: true, authorization: $authorization, loginCookie: true);
            $result = $this->authorize($this->restRequest(), static fn (): int => 7);
            self::assertInstanceOf(WP_Error::class, $result, $authorization);
            self::assertSame('csrf_token_mismatch', $result->get_error_code(), $authorization);

            // With the wp_rest nonce the same cookie request is accepted.
            $this->physical(applicationPassword: true, authorization: $authorization, loginCookie: true);
            self::assertTrue($this->authorize($this->restRequest(nonce: wp_create_nonce('wp_rest')), static fn (): int => 7), $authorization);
        }
    }

    #[Test]
    public function anEarlyUserWithoutAHeaderNeedsTheNonce(): void
    {
        // A user a plugin set early with wp_set_current_user(): no credential
        // WordPress validated, no header, no cookie.
        $this->physical(applicationPassword: false);

        $result = $this->authorize($this->restRequest());
        self::assertInstanceOf(WP_Error::class, $result);
        self::assertSame('csrf_token_mismatch', $result->get_error_code());
    }

    #[Test]
    public function aForgedAuthorizationHeaderDoesNotSkipTheOrigin(): void
    {
        // A page of another origin rides the victim's login cookie and adds
        // an Authorization header, which even a plugin check that answers
        // true does not turn stateless: the origin check refuses it, a valid
        // nonce included.
        $this->physical(applicationPassword: false, authorization: 'Bearer x', loginCookie: true);
        $authenticator = new WpAuthenticator(new NullLogger(), static fn (): int => 7);
        $request = $this->restRequest(origin: 'https://evil.example.test', nonce: wp_create_nonce('wp_rest'));
        self::assertFalse($authenticator->isStateless((new WpRequestFactory(false, $authenticator))->fromRestRequest($request)));

        $this->physical(applicationPassword: false, authorization: 'Bearer x', loginCookie: true);
        $result = $this->authorize($this->restRequest(origin: 'https://evil.example.test', nonce: wp_create_nonce('wp_rest')), static fn (): int => 7);
        self::assertInstanceOf(WP_Error::class, $result);
        self::assertSame('csrf_token_mismatch', $result->get_error_code());

        // A stateless request is refused from another origin too: the origin
        // check runs before the stateless hook.
        $this->physical(applicationPassword: true);
        $result = $this->authorize($this->restRequest(origin: 'https://evil.example.test'));
        self::assertInstanceOf(WP_Error::class, $result);
        self::assertSame('csrf_token_mismatch', $result->get_error_code());
    }

    #[Test]
    public function aCookieRequestNeedsTheWpRestNonce(): void
    {
        $this->physical(applicationPassword: false, loginCookie: true);
        $result = $this->authorize($this->restRequest());
        self::assertInstanceOf(WP_Error::class, $result);
        self::assertSame('csrf_token_mismatch', $result->get_error_code());

        // A nonce of the component's page action is not the REST action.
        $this->physical(applicationPassword: false, loginCookie: true);
        $result = $this->authorize($this->restRequest(nonce: wp_create_nonce(RestKernelHarness::COMPONENT . ':middag')));
        self::assertInstanceOf(WP_Error::class, $result);
        self::assertSame('csrf_token_mismatch', $result->get_error_code());

        $this->physical(applicationPassword: false, loginCookie: true);
        self::assertTrue($this->authorize($this->restRequest(nonce: wp_create_nonce('wp_rest'))));
    }

    #[Test]
    public function anAnonymousAndAPageRequestAreNeverStateless(): void
    {
        // Anonymous: the application password global alone is no user.
        $this->physical(applicationPassword: true);
        $GLOBALS['__wp_test_logged_in'] = false;
        $GLOBALS['__wp_test_user_id'] = 0;
        $authenticator = new WpAuthenticator(new NullLogger());
        self::assertFalse($authenticator->isStateless((new WpRequestFactory(false, $authenticator))->fromRestRequest($this->restRequest())));

        // A page (admin or front) of the same physical request.
        $this->physical(applicationPassword: true);
        $GLOBALS['__wp_test_serving_rest'] = false;
        $authenticator = new WpAuthenticator(new NullLogger());
        $factory = new WpRequestFactory(false, $authenticator);
        self::assertFalse($authenticator->isStateless($factory->fromGlobals(WpSurface::Admin)));
        self::assertFalse($authenticator->isStateless($factory->fromGlobals(WpSurface::Front)));
    }

    /**
     * Sets the physical request: a REST POST with no origin header, a user
     * with the capability, and the credential WordPress validated.
     */
    private function physical(bool $applicationPassword, ?string $authorization = null, bool $loginCookie = false): void
    {
        $GLOBALS['__wp_test_logged_in'] = true;
        $GLOBALS['__wp_test_user_id'] = 7;
        $GLOBALS['__wp_test_serving_rest'] = true;
        $GLOBALS['__wp_test_caps'] = ['acme_items_edit' => true];
        $_GET = [];
        $_POST = [];
        $_COOKIE = [];
        $_SERVER = ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/wp-json/acme/v1/items'];

        if ($applicationPassword) {
            $GLOBALS['__wp_test_app_password'] = 'b2b1c5c0-0000-4000-8000-000000000001';
            $_SERVER['HTTP_AUTHORIZATION'] = 'Basic YWRtaW46c2VjcmV0';
        } else {
            unset($GLOBALS['__wp_test_app_password']);
        }

        if ($authorization !== null) {
            $_SERVER['HTTP_AUTHORIZATION'] = $authorization;
        }

        if ($loginCookie) {
            if (!\defined('LOGGED_IN_COOKIE')) {
                \define('LOGGED_IN_COOKIE', 'wordpress_logged_in_test');
            }

            $_COOKIE[(string) \constant('LOGGED_IN_COOKIE')] = 'editor|1|token|hmac';
        }
    }

    private function restRequest(?string $origin = null, ?string $nonce = null): ConfigurableRestRequest
    {
        $request = new ConfigurableRestRequest();
        $request->set_method('POST');
        $request->restHeaders = [];

        if (isset($_SERVER['HTTP_AUTHORIZATION'])) {
            $request->restHeaders['authorization'] = [$_SERVER['HTTP_AUTHORIZATION']];
        }

        if ($origin !== null) {
            $request->restHeaders['origin'] = [$origin];
        }

        if ($nonce !== null) {
            $request->restHeaders['x_wp_nonce'] = [$nonce];
        }

        return $request;
    }

    /**
     * The permission callback of a kernel whose verifier has the host
     * session storage, as the bootstrap wires it.
     *
     * @param null|Closure(): ?int $bearerTokenCheck
     */
    private function authorize(ConfigurableRestRequest $request, ?Closure $bearerTokenCheck = null): true|WP_Error
    {
        return RestKernelHarness::kernel(authenticator: new WpAuthenticator(new NullLogger(), $bearerTokenCheck), hostSession: true)->authorize(StatelessProbeController::class, 'store', $request);
    }

    private function claimingRequest(): ConfigurableRestRequest
    {
        $request = new ConfigurableRestRequest();
        $request->set_method('POST');
        $request->query = ['stateless' => '1', '_stateless' => '1'];
        $request->bodyParams = ['stateless' => true];
        $request->urlParams = ['stateless' => '1'];
        $request->restHeaders = ['authorization' => ['Bearer forged'], 'x_middag_stateless' => ['1']];

        return $request;
    }
}

/**
 * @internal
 */
final class StatelessProbeController
{
    #[Auth(capabilities: ['items.edit'])]
    public function store(): void {}
}
