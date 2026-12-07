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

use Middag\Framework\Http\Security\Conformance\CsrfTokenVerifierConformanceTestCase;
use Middag\Framework\Http\Security\CsrfTokenVerifierInterface;
use Middag\WordPress\Http\Auth\WpAuthenticator;
use Middag\WordPress\Http\Session\WpSessionStorage;
use Middag\WordPress\Http\WpRequestFactory;
use Middag\WordPress\Runtime\WpComponentContext;
use Middag\WordPress\Security\WpNonceVerifier;
use Middag\WordPress\Tests\Http\ConfigurableRestRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * WP-004: the framework's CSRF verifier kit.
 *
 * @internal
 */
#[CoversClass(WpNonceVerifier::class)]
final class WpNonceVerifierConformanceTest extends CsrfTokenVerifierConformanceTestCase
{
    private ?WpNonceVerifier $verifier = null;

    private ?WpAuthenticator $authenticator = null;

    /** The user the token plugin names for the bearer of the request. */
    private ?int $bearerUser = null;

    /** @var array<int, mixed> */
    private array $saved = [];

    private RequestStack $requests;

    protected function setUp(): void
    {
        $this->saved = [$_SERVER, $_COOKIE];
        $this->requests = new RequestStack();
    }

    protected function tearDown(): void
    {
        [$_SERVER, $_COOKIE] = $this->saved;
        unset($GLOBALS['__wp_test_did_action'], $GLOBALS['__wp_test_options'], $GLOBALS['__wp_test_serving_rest'], $GLOBALS['__wp_test_logged_in'], $GLOBALS['__wp_test_user_id']);
    }

    /**
     * The verifier as the container wires it: with WordPress's session
     * storage, which opens the stateless hook only when WordPress has no
     * session for the request.
     */
    protected function verifier(): CsrfTokenVerifierInterface
    {
        if ($this->verifier instanceof WpNonceVerifier) {
            return $this->verifier;
        }

        $component = new WpComponentContext('acme', '1.0.0');
        $this->verifier = new WpNonceVerifier($component, $this->authenticator());
        $this->verifier->useHostSession(new WpSessionStorage($component, $this->requests, $this->authenticator(), sapi: 'fpm-fcgi'));

        return $this->verifier;
    }

    /**
     * A REST write of user 7 authenticated by a bearer token the plugin's
     * check confirms as user 7, with no login cookie: WordPress's stateless
     * case, built by the request factory from the physical request.
     */
    protected function statelessRequest(): Request
    {
        return $this->bearerRequest(7);
    }

    /**
     * The same request, with a token the plugin knows as user 8 while user 7
     * is the current user.
     */
    protected function statelessRequestOfAnotherUser(): Request
    {
        return $this->bearerRequest(8);
    }

    /**
     * WordPress computes the verdict once per process from the physical
     * request: a browser that holds the login cookie sends it from the
     * start. So the cookie goes into `$_COOKIE`, and a new authenticator and
     * verifier, as the new process builds them, adopt the request.
     */
    protected function withCookieSession(Request $request): void
    {
        if (!\defined('LOGGED_IN_COOKIE')) {
            \define('LOGGED_IN_COOKIE', 'wordpress_logged_in_test');
        }

        $_COOKIE[LOGGED_IN_COOKIE] = 'editor|1|token|hmac';
        $request->cookies->set(LOGGED_IN_COOKIE, 'editor|1|token|hmac');
        $this->authenticator = null;
        $this->verifier = null;
        $this->authenticator()->adopt($request);
        $this->makeMain($request);
    }

    protected function sign(Request $request, string $tokenId): void
    {
        $request->headers->set(WpNonceVerifier::NONCE_HEADER, $this->verifier()->getToken($request, $tokenId));
    }

    protected function signWith(Request $request, string $token): void
    {
        $request->headers->set(WpNonceVerifier::NONCE_HEADER, $token);
    }

    /**
     * Another plugin: its nonce action differs, so its token never validates here.
     */
    protected function anotherSessionVerifier(): CsrfTokenVerifierInterface
    {
        return new WpNonceVerifier(new WpComponentContext('other', '1.0.0'), new WpAuthenticator(new NullLogger()));
    }

    /**
     * The request the storage reads as the main request of the process.
     */
    private function makeMain(Request $request): void
    {
        while ($this->requests->pop() instanceof Request) {
            // A process has one main request.
        }

        $this->requests->push($request);
    }

    private function authenticator(): WpAuthenticator
    {
        return $this->authenticator ??= new WpAuthenticator(new NullLogger(), fn (): ?int => $this->bearerUser);
    }

    private function bearerRequest(int $tokenUser): Request
    {
        $GLOBALS['__wp_test_did_action'] = ['init' => 1];
        $GLOBALS['__wp_test_options'] = ['home' => 'https://app.example.test', 'siteurl' => 'https://app.example.test'];
        $GLOBALS['__wp_test_serving_rest'] = true;
        $GLOBALS['__wp_test_logged_in'] = true;
        $GLOBALS['__wp_test_user_id'] = 7;
        $_COOKIE = [];
        $_SERVER = ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/wp-json/acme/v1/x', 'HTTP_HOST' => 'app.example.test', 'HTTPS' => 'on', 'HTTP_AUTHORIZATION' => 'Bearer opaque-token'];
        $this->bearerUser = $tokenUser;
        $rest = new ConfigurableRestRequest();
        $rest->set_method('POST');

        $request = (new WpRequestFactory(false, $this->authenticator()))->fromRestRequest($rest);
        $this->makeMain($request);

        return $request;
    }
}
