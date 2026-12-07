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
use Middag\WordPress\Support\SecuritySupport;
use Middag\WordPress\Tests\Http\ConfigurableRestRequest;
use PhpToken;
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
 * WP-004, rules 3, 4, 6, 8 and 13.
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

    #[Test]
    public function tokensGoThroughTheSecuritySeam(): void
    {
        // The seam answers what WordPress answers: a token the host hands out
        // for the action is the one getToken() returns and isRequestValid() accepts.
        $GLOBALS['__wp_test_nonces'] = ['acme:middag' => 'seam-token'];

        try {
            $request = Request::create('https://app.example.test/x', 'POST');
            self::assertSame(SecuritySupport::createNonce('acme:middag'), $this->verifier()->getToken($request, 'middag'));
            self::assertSame('seam-token', $this->verifier()->getToken($request, 'middag'));

            $request->headers->set('X-WP-Nonce', 'seam-token');
            self::assertTrue($this->verifier()->isRequestValid($request, 'middag'));

            $request->headers->set('X-WP-Nonce', 'nonce-acme:middag');
            self::assertFalse($this->verifier()->isRequestValid($request, 'middag'));
        } finally {
            unset($GLOBALS['__wp_test_nonces']);
        }

        // getToken() and isTokenValid() call the seam, and neither calls a
        // WordPress nonce function itself.
        foreach (['getToken' => 'SecuritySupport::createNonce', 'isTokenValid' => 'SecuritySupport::verifyNonce'] as $method => $seam) {
            $body = $this->bodyOf($method);
            self::assertStringContainsString($seam, $body, $method);

            foreach (['wp_create_nonce', 'wp_verify_nonce', 'wp_nonce_url', 'wp_nonce_field', 'check_admin_referer', 'check_ajax_referer'] as $function) {
                self::assertStringNotContainsString($function, $body, $method . ' calls ' . $function);
            }
        }
    }

    #[Test]
    public function aNonceOfAnotherActionIsRefused(): void
    {
        $this->hashedNonces(function (): void {
            // A nonce of another token id of the same plugin.
            self::assertFalse($this->post(WpSurface::Admin, $this->nonceAs('acme:delete_order')));
            self::assertFalse($this->post(WpSurface::Front, $this->nonceAs('acme:delete_order')));
            // The REST action on a page, and a page action on REST.
            self::assertFalse($this->post(WpSurface::Admin, $this->nonceAs('wp_rest')));
            self::assertFalse($this->post(WpSurface::Rest, $this->nonceAs('acme:middag')));
            // The bare token id, without the component.
            self::assertFalse($this->post(WpSurface::Admin, $this->nonceAs('middag')));

            self::assertTrue($this->post(WpSurface::Admin, $this->nonceAs('acme:middag')));
            self::assertTrue($this->post(WpSurface::Rest, $this->nonceAs('wp_rest')));
        });
    }

    #[Test]
    public function aNonceOfAnotherUserIsRefused(): void
    {
        $this->hashedNonces(function (): void {
            // The attacker's own nonce, issued to user 8 in their own session,
            // sent in a request of user 7.
            $foreign = $this->nonceAs('acme:middag', user: 8, session: 'attacker-session');
            $foreignRest = $this->nonceAs('wp_rest', user: 8, session: 'attacker-session');

            self::assertFalse($this->post(WpSurface::Admin, $foreign));
            self::assertFalse($this->post(WpSurface::Rest, $foreignRest));
            // The nonce of the logged-out visitor is not the user's either.
            self::assertFalse($this->post(WpSurface::Admin, $this->nonceAs('acme:middag', user: 0, session: '')));
        });
    }

    #[Test]
    public function aNonceOfAnOldSessionIsRefused(): void
    {
        $this->hashedNonces(function (): void {
            // The same user, another login session (another session token).
            $old = $this->nonceAs('acme:middag', user: 7, session: 'session-old');

            self::assertFalse($this->post(WpSurface::Admin, $old));
            self::assertFalse($this->post(WpSurface::Rest, $this->nonceAs('wp_rest', user: 7, session: 'session-old')));
            self::assertTrue($this->post(WpSurface::Admin, $this->nonceAs('acme:middag')));
        });
    }

    #[Test]
    public function aNonceStopsValidatingAfterANewLogin(): void
    {
        $this->hashedNonces(function (): void {
            $nonce = $this->verifier()->getToken($this->surfaceRequest(WpSurface::Admin), 'middag');
            $restNonce = $this->verifier()->getToken($this->surfaceRequest(WpSurface::Rest), 'middag');
            self::assertTrue($this->post(WpSurface::Admin, $nonce));
            self::assertTrue($this->post(WpSurface::Rest, $restNonce));

            // The user logs in again: WordPress issues a new session token.
            $GLOBALS['__wp_test_session_token'] = 'session-after-login';

            self::assertFalse($this->post(WpSurface::Admin, $nonce));
            self::assertFalse($this->post(WpSurface::Rest, $restNonce));
        });
    }

    #[Test]
    public function aNonceStopsValidatingForAnotherUser(): void
    {
        $this->hashedNonces(function (): void {
            $nonce = $this->verifier()->getToken($this->surfaceRequest(WpSurface::Admin), 'middag');
            $restNonce = $this->verifier()->getToken($this->surfaceRequest(WpSurface::Rest), 'middag');

            // Another user is current in the same browser, with a session of their own.
            $GLOBALS['__wp_test_user_id'] = 8;
            $GLOBALS['__wp_test_session_token'] = 'session-of-user-8';

            self::assertFalse($this->post(WpSurface::Admin, $nonce));
            self::assertFalse($this->post(WpSurface::Rest, $restNonce));

            // Logged out: the nonce of user 7 is not the visitor's either.
            $GLOBALS['__wp_test_user_id'] = 0;
            $GLOBALS['__wp_test_logged_in'] = false;
            $GLOBALS['__wp_test_session_token'] = '';
            self::assertFalse($this->post(WpSurface::Admin, $nonce));
        });
    }

    #[Test]
    public function aNonceStopsValidatingAfter24Hours(): void
    {
        $this->hashedNonces(function (): void {
            $nonce = $this->verifier()->getToken($this->surfaceRequest(WpSurface::Admin), 'middag');
            $restNonce = $this->verifier()->getToken($this->surfaceRequest(WpSurface::Rest), 'middag');

            // Twelve hours later the nonce is in its second tick and still valid.
            $GLOBALS['__wp_test_time_offset'] = 12 * 3600;
            self::assertTrue($this->post(WpSurface::Admin, $nonce));
            self::assertTrue($this->post(WpSurface::Rest, $restNonce));

            // Twenty-four hours later it is two ticks old and refused.
            $GLOBALS['__wp_test_time_offset'] = 24 * 3600;
            self::assertFalse($this->post(WpSurface::Admin, $nonce));
            self::assertFalse($this->post(WpSurface::Rest, $restNonce));
        });
    }

    #[Test]
    public function candidatesAreInTheDocumentedOrder(): void
    {
        $candidates = new ReflectionMethod(WpNonceVerifier::class, 'candidates');

        $request = Request::create('https://app.example.test/x?_wpnonce=query', 'POST', ['_wpnonce' => 'payload', '_token' => 'field']);
        $request->headers->set('X-WP-Nonce', 'header');
        $request->headers->set('X-CSRF-Token', 'csrf-header');
        $request->headers->set('X-XSRF-TOKEN', 'xsrf-header');

        self::assertSame(['header', 'payload', 'query', 'csrf-header', 'xsrf-header', 'field'], $candidates->invoke($this->verifier(), $request));

        // A JSON payload is read as the payload; empty values are dropped and
        // a value sent twice is tried once, in its first place.
        $json = Request::create('https://app.example.test/x?_wpnonce=same', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], (string) json_encode(['_wpnonce' => 'json']));
        $json->headers->set('X-WP-Nonce', '');
        $json->headers->set('X-CSRF-Token', 'same');

        self::assertSame(['json', 'same'], $candidates->invoke($this->verifier(), $json));

        // A body that is not a payload is no candidate and no failure.
        $broken = Request::create('https://app.example.test/x', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{not json');
        $broken->headers->set('X-WP-Nonce', 'header');
        self::assertSame(['header'], $candidates->invoke($this->verifier(), $broken));
    }

    #[Test]
    public function theOriginIsTheSiteUrl(): void
    {
        $this->siteGlobals(['home' => 'https://shop.example.test', 'siteurl' => 'https://shop.example.test'], function (): void {
            foreach (WpSurface::cases() as $surface) {
                self::assertTrue($this->sitePost($surface, ['HTTP_ORIGIN' => 'https://shop.example.test', 'HTTP_HOST' => 'shop.example.test']), $surface->value);
                self::assertTrue($this->sitePost($surface, ['HTTP_REFERER' => 'https://shop.example.test/page', 'HTTP_HOST' => 'shop.example.test']), $surface->value . ' referer');

                // The scheme and the port are part of the origin.
                self::assertFalse($this->sitePost($surface, ['HTTP_ORIGIN' => 'http://shop.example.test', 'HTTP_HOST' => 'shop.example.test']), $surface->value . ' http');
                self::assertFalse($this->sitePost($surface, ['HTTP_ORIGIN' => 'https://shop.example.test:8443', 'HTTP_HOST' => 'shop.example.test']), $surface->value . ' port');
                self::assertFalse($this->sitePost($surface, ['HTTP_ORIGIN' => 'https://evil.example.test', 'HTTP_HOST' => 'shop.example.test']), $surface->value . ' foreign');

                self::assertSame('https://shop.example.test', $this->surfaceRequest($surface, ['HTTP_HOST' => 'shop.example.test'])->getSchemeAndHttpHost(), $surface->value);
            }
        });
    }

    #[Test]
    public function aForgedHostHeaderChangesNothing(): void
    {
        $this->siteGlobals(['home' => 'https://shop.example.test', 'siteurl' => 'https://shop.example.test'], function (): void {
            $forged = ['HTTP_HOST' => 'evil.example.test', 'SERVER_NAME' => 'evil.example.test', 'SERVER_PORT' => '8080', 'HTTP_X_FORWARDED_HOST' => 'evil.example.test'];

            foreach (WpSurface::cases() as $surface) {
                // An origin that names the forged host is foreign.
                self::assertFalse($this->sitePost($surface, ['HTTP_ORIGIN' => 'https://evil.example.test', ...$forged]), $surface->value);
                self::assertFalse($this->sitePost($surface, ['HTTP_ORIGIN' => 'https://evil.example.test:8080', ...$forged]), $surface->value . ' with the port');
                // The site's origin stays the origin.
                self::assertTrue($this->sitePost($surface, ['HTTP_ORIGIN' => 'https://shop.example.test', ...$forged]), $surface->value);

                // A URL generated from the request carries the site's host.
                $request = $this->surfaceRequest($surface, $forged);
                self::assertSame('https://shop.example.test', $request->getSchemeAndHttpHost(), $surface->value);
                self::assertSame('https://shop.example.test/orders/7', $request->getUriForPath('/orders/7'), $surface->value);
            }
        });
    }

    #[Test]
    public function aSameOriginPostBehindAProxyIsAccepted(): void
    {
        $this->siteGlobals(['home' => 'https://shop.example.test', 'siteurl' => 'https://shop.example.test'], function (): void {
            // A reverse proxy forwards to an internal host name over plain HTTP.
            $proxied = ['HTTP_HOST' => 'wordpress.internal:8080', 'SERVER_NAME' => 'wordpress.internal', 'SERVER_PORT' => '8080', 'REMOTE_ADDR' => '10.0.0.2', 'HTTP_X_FORWARDED_FOR' => '203.0.113.9', 'HTTP_X_FORWARDED_PROTO' => 'https', 'HTTP_X_FORWARDED_HOST' => 'shop.example.test'];

            foreach (WpSurface::cases() as $surface) {
                self::assertTrue($this->sitePost($surface, ['HTTP_ORIGIN' => 'https://shop.example.test', ...$proxied]), $surface->value);
                self::assertTrue($this->sitePost($surface, ['HTTP_REFERER' => 'https://shop.example.test/wp-admin/admin.php?page=acme', 'HTTP_SEC_FETCH_SITE' => 'same-origin', ...$proxied]), $surface->value . ' referer');
                // The internal name is no origin of the site.
                self::assertFalse($this->sitePost($surface, ['HTTP_ORIGIN' => 'http://wordpress.internal:8080', ...$proxied]), $surface->value . ' internal');
            }
        });
    }

    #[Test]
    public function siteurlDifferentFromHomeChecksEachSurface(): void
    {
        // Another host for the admin.
        $this->siteGlobals(['home' => 'https://www.shop.test', 'siteurl' => 'https://cms.shop.test'], function (): void {
            self::assertTrue($this->sitePost(WpSurface::Admin, ['HTTP_ORIGIN' => 'https://cms.shop.test']));
            self::assertFalse($this->sitePost(WpSurface::Admin, ['HTTP_ORIGIN' => 'https://www.shop.test']));

            foreach ([WpSurface::Front, WpSurface::Rest] as $surface) {
                self::assertTrue($this->sitePost($surface, ['HTTP_ORIGIN' => 'https://www.shop.test']), $surface->value);
                self::assertFalse($this->sitePost($surface, ['HTTP_ORIGIN' => 'https://cms.shop.test']), $surface->value);
            }
        });

        // FORCE_SSL_ADMIN: the same host, the admin on https only.
        $this->siteGlobals(['home' => 'http://shop.test', 'siteurl' => 'https://shop.test'], function (): void {
            self::assertTrue($this->sitePost(WpSurface::Admin, ['HTTP_ORIGIN' => 'https://shop.test']));
            self::assertFalse($this->sitePost(WpSurface::Admin, ['HTTP_ORIGIN' => 'http://shop.test']));

            foreach ([WpSurface::Front, WpSurface::Rest] as $surface) {
                self::assertTrue($this->sitePost($surface, ['HTTP_ORIGIN' => 'http://shop.test']), $surface->value);
                self::assertFalse($this->sitePost($surface, ['HTTP_ORIGIN' => 'https://shop.test']), $surface->value);
            }
        });
    }

    #[Test]
    public function aTlsProxyWithIsSslFalseKeepsTheStoredScheme(): void
    {
        $this->siteGlobals(['home' => 'https://shop.example.test', 'siteurl' => 'https://shop.example.test'], function (): void {
            // The proxy ends TLS: PHP sees plain HTTP and is_ssl() is false.
            $GLOBALS['__wp_test_is_ssl'] = false;
            $plain = ['HTTP_HOST' => 'shop.example.test', 'SERVER_PORT' => '80'];
            self::assertFalse(is_ssl());

            foreach (WpSurface::cases() as $surface) {
                self::assertTrue($this->sitePost($surface, ['HTTP_ORIGIN' => 'https://shop.example.test', ...$plain]), $surface->value);
                self::assertFalse($this->sitePost($surface, ['HTTP_ORIGIN' => 'http://shop.example.test', ...$plain]), $surface->value . ' http');
                self::assertTrue($this->surfaceRequest($surface, $plain)->isSecure(), $surface->value);
            }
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

    /**
     * Runs `$test` with the nonce of WordPress (`wp-includes/pluggable.php`):
     * bound to the tick, the action, the user and the session token. User 7
     * is logged in with the session `session-a`.
     */
    private function hashedNonces(Closure $test): void
    {
        $this->siteGlobals(['home' => 'https://example.test', 'siteurl' => 'https://example.test'], function () use ($test): void {
            $GLOBALS['__wp_test_nonce_hashed'] = true;
            $GLOBALS['__wp_test_logged_in'] = true;
            $GLOBALS['__wp_test_user_id'] = 7;
            $GLOBALS['__wp_test_session_token'] = 'session-a';

            try {
                $test();
            } finally {
                unset($GLOBALS['__wp_test_nonce_hashed'], $GLOBALS['__wp_test_logged_in'], $GLOBALS['__wp_test_user_id'], $GLOBALS['__wp_test_session_token'], $GLOBALS['__wp_test_time_offset']);
            }
        });
    }

    /**
     * The nonce of `$action` as WordPress issues it to `$user` in `$session`;
     * the current user and session are restored afterwards.
     */
    private function nonceAs(string $action, ?int $user = null, ?string $session = null): string
    {
        $saved = [$GLOBALS['__wp_test_user_id'] ?? 0, $GLOBALS['__wp_test_session_token'] ?? ''];
        $GLOBALS['__wp_test_user_id'] = $user ?? $saved[0];
        $GLOBALS['__wp_test_session_token'] = $session ?? $saved[1];

        try {
            return wp_create_nonce($action);
        } finally {
            [$GLOBALS['__wp_test_user_id'], $GLOBALS['__wp_test_session_token']] = $saved;
        }
    }

    /**
     * A same-origin POST of the surface carrying `$nonce` in `_wpnonce`,
     * checked by the plugin's verifier for the default token id.
     */
    private function post(WpSurface $surface, string $nonce): bool
    {
        $_POST = ['_wpnonce' => $nonce];
        $request = $this->surfaceRequest($surface, ['HTTP_ORIGIN' => 'https://example.test']);

        return $this->verifier()->isRequestValid($request, 'middag');
    }

    /**
     * Runs `$test` with the stored `home` and `siteurl` options and restores
     * the superglobals and the stub state.
     *
     * @param array{home: string, siteurl: string} $options
     */
    private function siteGlobals(array $options, Closure $test): void
    {
        $saved = [$_GET, $_POST, $_COOKIE, $_SERVER];
        $GLOBALS['__wp_test_options'] = $options;
        $GLOBALS['__wp_test_did_action'] = ['init' => 1];
        $_GET = [];
        $_POST = [];
        $_COOKIE = [];

        try {
            $test();
        } finally {
            [$_GET, $_POST, $_COOKIE, $_SERVER] = $saved;
            unset($GLOBALS['__wp_test_options'], $GLOBALS['__wp_test_did_action'], $GLOBALS['__wp_test_is_ssl']);
        }
    }

    /**
     * The request the factory builds for a POST of the surface with these
     * server values.
     *
     * @param array<string, string> $server
     */
    private function surfaceRequest(WpSurface $surface, array $server = []): Request
    {
        $_SERVER = ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => $surface === WpSurface::Rest ? '/wp-json/acme/v1/items' : '/x', ...$server];

        return (new WpRequestFactory())->fromGlobals($surface);
    }

    /**
     * A POST of the surface with the server values, signed with the
     * verifier's own token for the request, and its verdict.
     *
     * @param array<string, string> $server
     */
    private function sitePost(WpSurface $surface, array $server): bool
    {
        $_POST = ['_wpnonce' => $this->verifier()->getToken($this->surfaceRequest($surface, $server), 'middag')];

        return $this->verifier()->isRequestValid($this->surfaceRequest($surface, $server), 'middag');
    }

    /**
     * The code of a method of the verifier, comments left out.
     */
    private function bodyOf(string $method): string
    {
        $reflection = new ReflectionMethod(WpNonceVerifier::class, $method);
        $lines = \array_slice((array) file((string) $reflection->getFileName()), (int) $reflection->getStartLine() - 1, (int) $reflection->getEndLine() - (int) $reflection->getStartLine() + 1);
        $code = '';

        foreach (PhpToken::tokenize("<?php\n" . implode('', $lines)) as $token) {
            if (!$token->is([\T_COMMENT, \T_DOC_COMMENT])) {
                $code .= $token->text;
            }
        }

        return $code;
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
