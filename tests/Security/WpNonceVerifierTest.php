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
use Middag\Framework\Http\Security\AbstractCsrfTokenVerifier;
use Middag\WordPress\Http\Auth\WpAuthenticator;
use Middag\WordPress\Http\Session\WpSessionStorage;
use Middag\WordPress\Http\WpRequestFactory;
use Middag\WordPress\Http\WpSurface;
use Middag\WordPress\Runtime\WpComponentContext;
use Middag\WordPress\Security\WpNonceVerifier;
use Middag\WordPress\Tests\Http\ConfigurableRestRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use ReflectionClass;
use ReflectionMethod;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

require_once __DIR__ . '/../stubs/wp-request-stubs.php';

/**
 * WP-004, rules 3, 4 and 6.
 *
 * @internal
 */
#[CoversClass(WpNonceVerifier::class)]
final class WpNonceVerifierTest extends TestCase
{
    #[Test]
    public function theActionIsComponentAndTokenIdOnPagesAndWpRestOnRest(): void
    {
        $page = Request::create('https://app.example.test/x', 'POST');
        $rest = Request::create('https://app.example.test/x', 'POST');
        $rest->attributes->set(WpRequestFactory::SURFACE_ATTRIBUTE, WpSurface::Rest->value);

        self::assertSame('acme:middag', $this->verifier()->actionFor($page, 'middag'));
        self::assertSame('acme:delete_order', $this->verifier()->actionFor($page, 'delete_order'));
        self::assertSame('wp_rest', $this->verifier()->actionFor($rest, 'delete_order'));
    }

    #[Test]
    public function aNonceOfAnotherPluginIsRefused(): void
    {
        $request = Request::create('https://app.example.test/x', 'POST');
        $request->headers->set('X-WP-Nonce', (new WpNonceVerifier(new WpComponentContext('other', '1.0.0'), new WpAuthenticator(new NullLogger())))->getToken($request, 'middag'));

        self::assertFalse($this->verifier()->isRequestValid($request, 'middag'));
    }

    #[Test]
    public function aForeignOriginIsRefusedEvenWithAValidToken(): void
    {
        // The origin is the stored home or siteurl option (WP-004, rule 13),
        // never the Host header the client sent.
        $saved = [$_GET, $_POST, $_COOKIE, $_SERVER, $GLOBALS['__wp_test_options'] ?? null, $GLOBALS['__wp_test_did_action'] ?? null];
        $GLOBALS['__wp_test_options'] = ['home' => 'https://shop.example.test', 'siteurl' => 'https://shop.example.test'];
        $GLOBALS['__wp_test_did_action'] = ['init' => 1];
        $_GET = [];
        $_COOKIE = [];

        try {
            $token = $this->verifier()->getToken(Request::create('/'), 'middag');

            foreach ([
                'foreign origin' => ['HTTP_ORIGIN' => 'https://evil.example.test', 'HTTP_HOST' => 'shop.example.test'],
                'forged host, origin of that host' => ['HTTP_ORIGIN' => 'https://evil.example.test', 'HTTP_HOST' => 'evil.example.test'],
                'foreign referer' => ['HTTP_REFERER' => 'https://evil.example.test/form', 'HTTP_HOST' => 'shop.example.test'],
                'cross-site fetch' => ['HTTP_SEC_FETCH_SITE' => 'cross-site', 'HTTP_HOST' => 'shop.example.test'],
            ] as $case => $headers) {
                foreach ([WpSurface::Admin, WpSurface::Front] as $surface) {
                    $_SERVER = ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/x', ...$headers];
                    $_POST = ['_wpnonce' => $token];

                    self::assertFalse($this->verifier()->isRequestValid((new WpRequestFactory())->fromGlobals($surface), 'middag'), $case . ' on ' . $surface->value);
                }
            }

            $_SERVER = ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/x', 'HTTP_ORIGIN' => 'https://shop.example.test', 'HTTP_HOST' => 'internal.local'];
            $_POST = ['_wpnonce' => $token];
            self::assertTrue($this->verifier()->isRequestValid((new WpRequestFactory())->fromGlobals(WpSurface::Admin), 'middag'), 'the site origin behind a proxy host');
        } finally {
            [$_GET, $_POST, $_COOKIE, $_SERVER, $GLOBALS['__wp_test_options'], $GLOBALS['__wp_test_did_action']] = $saved;
        }
    }

    #[Test]
    public function everyCandidateSourceIsRead(): void
    {
        $token = $this->verifier()->getToken(Request::create('/'), 'middag');

        foreach ([
            static fn (Request $r) => $r->headers->set('X-WP-Nonce', $token),
            static fn (Request $r) => $r->request->set('_wpnonce', $token),
            static fn (Request $r) => $r->query->set('_wpnonce', $token),
            static fn (Request $r) => $r->headers->set('X-CSRF-Token', $token),
        ] as $index => $sign) {
            $request = Request::create('https://app.example.test/x', 'POST');
            $sign($request);
            self::assertTrue($this->verifier()->isRequestValid($request, 'middag'), (string) $index);
        }
    }

    #[Test]
    public function anActionUrlCarriesTheNonceOfTheComponentAndTheTokenId(): void
    {
        $url = $this->verifier()->actionUrl('https://app.example.test/wp-admin/admin.php?page=acme', 'delete_order');

        self::assertSame('https://app.example.test/wp-admin/admin.php?page=acme&_wpnonce=' . rawurlencode(wp_create_nonce('acme:delete_order')), $url);

        // The link of one plugin never carries a nonce another plugin accepts.
        $other = (new WpNonceVerifier(new WpComponentContext('other', '1.0.0'), new WpAuthenticator(new NullLogger())))->actionUrl('https://app.example.test/x', 'delete_order');
        self::assertStringNotContainsString(rawurlencode(wp_create_nonce('acme:delete_order')), $other);
    }

    #[Test]
    public function aStatelessRequestIsValidThroughTheStatelessHook(): void
    {
        $this->statelessGlobals(function (): void {
            $authenticator = new WpAuthenticator(new NullLogger());
            $verifier = new WpNonceVerifier(new WpComponentContext('acme', '1.0.0'), $authenticator);
            $verifier->useHostSession(new WpSessionStorage(new WpComponentContext('acme', '1.0.0'), new RequestStack(), $authenticator));

            $factory = new WpRequestFactory(false, $authenticator);

            // An application password WordPress validated, no token sent.
            self::assertTrue($verifier->isRequestValid($factory->fromRestRequest($this->restPost()), 'middag'));

            // It arrives as HTTP Basic, which the browser sends again by
            // itself: the origin check runs first and another origin is refused.
            self::assertFalse($verifier->isRequestValid($factory->fromRestRequest($this->restPost('https://evil.example.test')), 'middag'));

            // Without the host session storage the hook is never asked.
            $unwired = new WpNonceVerifier(new WpComponentContext('acme', '1.0.0'), $authenticator);
            self::assertFalse($unwired->isRequestValid($factory->fromRestRequest($this->restPost()), 'middag'));
        });
    }

    #[Test]
    public function aBearerThePluginConfirmsIsValidFromAnyOrigin(): void
    {
        $this->statelessGlobals(function (): void {
            // No application password and no Basic: a bearer token the
            // plugin's check confirms, which a browser never attaches by itself.
            unset($GLOBALS['__wp_test_app_password'], $_SERVER['PHP_AUTH_USER'], $_SERVER['PHP_AUTH_PW']);
            $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer opaque-token';
            $authenticator = new WpAuthenticator(new NullLogger(), static fn (): int => 7);
            $verifier = new WpNonceVerifier(new WpComponentContext('acme', '1.0.0'), $authenticator);
            $verifier->useHostSession(new WpSessionStorage(new WpComponentContext('acme', '1.0.0'), new RequestStack(), $authenticator));

            $factory = new WpRequestFactory(false, $authenticator);

            self::assertTrue($verifier->isRequestValid($factory->fromRestRequest($this->restPost('https://elsewhere.example')), 'middag'));

            // The same bearer with Basic credentials beside it is checked for its origin.
            $_SERVER['PHP_AUTH_USER'] = 'admin';
            $withBasic = new WpAuthenticator(new NullLogger(), static fn (): int => 7);
            $basicVerifier = new WpNonceVerifier(new WpComponentContext('acme', '1.0.0'), $withBasic);
            $basicVerifier->useHostSession(new WpSessionStorage(new WpComponentContext('acme', '1.0.0'), new RequestStack(), $withBasic));
            self::assertFalse($basicVerifier->isRequestValid((new WpRequestFactory(false, $withBasic))->fromRestRequest($this->restPost('https://elsewhere.example')), 'middag'));
        });
    }

    #[Test]
    public function onlyTheStatelessHookIsAnswered(): void
    {
        // isRequestValid() is the framework's final method; the verifier
        // declares only the hook among the decision steps.
        $class = new ReflectionClass(WpNonceVerifier::class);
        self::assertTrue($class->getMethod('isRequestValid')->isFinal());
        self::assertSame(AbstractCsrfTokenVerifier::class, $class->getMethod('isRequestValid')->getDeclaringClass()->getName());
        self::assertSame(WpNonceVerifier::class, $class->getMethod('statelessRequestIsValid')->getDeclaringClass()->getName());

        $this->statelessGlobals(function (): void {
            $authenticator = new WpAuthenticator(new NullLogger());
            $verifier = new WpNonceVerifier(new WpComponentContext('acme', '1.0.0'), $authenticator);
            $hook = new ReflectionMethod(WpNonceVerifier::class, 'statelessRequestIsValid');
            $factory = new WpRequestFactory(false, $authenticator);

            self::assertTrue($hook->invoke($verifier, $factory->fromRestRequest($this->restPost()), 'middag'));
            // A request the factory did not build is not stateless: null, never false.
            self::assertNull($hook->invoke($verifier, Request::create('https://example.test/wp-json/acme/v1/items', 'POST'), 'middag'));

            unset($GLOBALS['__wp_test_app_password']);
            $cookieBased = new WpAuthenticator(new NullLogger());
            $cookieVerifier = new WpNonceVerifier(new WpComponentContext('acme', '1.0.0'), $cookieBased);
            self::assertNull($hook->invoke($cookieVerifier, (new WpRequestFactory(false, $cookieBased))->fromRestRequest($this->restPost()), 'middag'));
        });
    }

    /**
     * Runs `$test` on a REST request WordPress authenticated with an
     * application password, no login cookie, and restores the globals.
     */
    private function statelessGlobals(Closure $test): void
    {
        $saved = [$_SERVER, $_COOKIE];
        $GLOBALS['__wp_test_did_action'] = ['init' => 1];
        $GLOBALS['__wp_test_options'] = ['home' => 'https://example.test', 'siteurl' => 'https://example.test'];
        $GLOBALS['__wp_test_serving_rest'] = true;
        $GLOBALS['__wp_test_logged_in'] = true;
        $GLOBALS['__wp_test_user_id'] = 7;
        $GLOBALS['__wp_test_app_password'] = 'b2b1c5c0-0000-4000-8000-000000000001';
        $_COOKIE = [];
        // WordPress reads an application password from HTTP Basic.
        $_SERVER = ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/wp-json/acme/v1/items', 'PHP_AUTH_USER' => 'admin', 'PHP_AUTH_PW' => 'abcd efgh ijkl mnop qrst uvwx'];

        try {
            $test();
        } finally {
            [$_SERVER, $_COOKIE] = $saved;
            unset($GLOBALS['__wp_test_did_action'], $GLOBALS['__wp_test_options'], $GLOBALS['__wp_test_serving_rest'], $GLOBALS['__wp_test_logged_in'], $GLOBALS['__wp_test_user_id'], $GLOBALS['__wp_test_app_password']);
        }
    }

    private function restPost(?string $origin = null): ConfigurableRestRequest
    {
        $request = new ConfigurableRestRequest();
        $request->set_method('POST');
        $request->restHeaders = $origin === null ? [] : ['origin' => [$origin]];

        return $request;
    }

    private function verifier(): WpNonceVerifier
    {
        return new WpNonceVerifier(new WpComponentContext('acme', '1.0.0'), new WpAuthenticator(new NullLogger()));
    }
}
