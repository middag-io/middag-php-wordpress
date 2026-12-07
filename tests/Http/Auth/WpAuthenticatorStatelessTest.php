<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Http\Auth;

use Closure;
use Middag\WordPress\Http\Auth\WpAuthenticator;
use Middag\WordPress\Http\WpRequestFactory;
use Middag\WordPress\Http\WpSurface;
use Middag\WordPress\Tests\Http\ConfigurableRestRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\Component\HttpFoundation\Request;

require_once __DIR__ . '/../../stubs/wp-request-stubs.php';

/**
 * WP-008, rule 7: only the authenticator says which request is stateless,
 * once per process, from WordPress's state and the physical request: a REST
 * request with a credential WordPress validated (an application password,
 * or a bearer token the plugin's check confirms) and no login cookie. The
 * verdict is answered only for a request the factory built from the
 * physical request, and the request object never changes it.
 *
 * @internal
 */
#[CoversClass(WpAuthenticator::class)]
#[CoversClass(WpRequestFactory::class)]
final class WpAuthenticatorStatelessTest extends TestCase
{
    /** @var array<int, mixed> */
    private array $saved = [];

    protected function setUp(): void
    {
        $this->saved = [$_SERVER, $_COOKIE];
        $GLOBALS['__wp_test_did_action'] = ['init' => 1];
        $GLOBALS['__wp_test_options'] = ['home' => 'https://example.test', 'siteurl' => 'https://example.test'];
        // A REST request on which WordPress validated an application
        // password, with no login cookie: the stateless case.
        $GLOBALS['__wp_test_serving_rest'] = true;
        $GLOBALS['__wp_test_app_password'] = 'b2b1c5c0-0000-4000-8000-000000000001';
        $GLOBALS['__wp_test_logged_in'] = true;
        $GLOBALS['__wp_test_user_id'] = 7;
        $_COOKIE = [];
        $_SERVER = ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/wp-json/acme/v1/x'];
    }

    protected function tearDown(): void
    {
        [$_SERVER, $_COOKIE] = $this->saved;
        unset($GLOBALS['__wp_test_current_action'], $GLOBALS['__wp_test_did_action'], $GLOBALS['__wp_test_options'], $GLOBALS['__wp_test_serving_rest'], $GLOBALS['__wp_test_app_password'], $GLOBALS['__wp_test_logged_in'], $GLOBALS['__wp_test_user_id']);
    }

    #[Test]
    public function aRequestTheFactoryDidNotBuildIsNotStateless(): void
    {
        $authenticator = new WpAuthenticator(new NullLogger());
        $factory = new WpRequestFactory(false, $authenticator);

        // The same physical request, built by the factory, is stateless.
        self::assertTrue($authenticator->isStateless($factory->fromRestRequest(new ConfigurableRestRequest())));
        self::assertTrue($authenticator->isStateless($factory->fromGlobals(WpSurface::Rest)));

        // A request a caller built, a copy of a factory request, or one a
        // factory without the authenticator built, is never stateless.
        $built = $factory->fromRestRequest(new ConfigurableRestRequest());
        self::assertFalse($authenticator->isStateless(Request::create('https://example.test/wp-json/acme/v1/x', 'POST')));
        self::assertFalse($authenticator->isStateless($built->duplicate()));
        self::assertFalse($authenticator->isStateless(clone $built));
        self::assertFalse($authenticator->isStateless((new WpRequestFactory())->fromRestRequest(new ConfigurableRestRequest())));
        self::assertFalse((new WpAuthenticator(new NullLogger()))->isStateless($built));
    }

    #[Test]
    public function anApplicationPasswordWithoutCookieIsStateless(): void
    {
        self::assertTrue($this->verdict());
    }

    #[Test]
    public function aBearerNeedsThePluginCheck(): void
    {
        unset($GLOBALS['__wp_test_app_password']);
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer opaque-token';

        self::assertFalse($this->verdict(), 'Without the plugin check a bearer is never stateless.');
        self::assertFalse($this->verdict(static fn (): ?int => null));
        self::assertFalse($this->verdict(static fn (): never => throw new RuntimeException('The token plugin is down.')));
        self::assertTrue($this->verdict(static fn (): int => 7));

        // The check answers for a bearer token only: another scheme is never stateless.
        $_SERVER['HTTP_AUTHORIZATION'] = 'Basic YWRtaW46c2VjcmV0';
        self::assertFalse($this->verdict(static fn (): int => 7));

        // The redirect form of the header some servers set reads the same.
        unset($_SERVER['HTTP_AUTHORIZATION']);
        $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] = 'bearer opaque-token';
        self::assertTrue($this->verdict(static fn (): int => 7));
    }

    #[Test]
    public function aBearerIsStatelessOnlyWhenItsTokenSetTheCurrentUser(): void
    {
        // Another determine_current_user filter (an SSO cookie that is not a
        // WordPress login cookie) picked user 7, and a page of another origin
        // added the attacker's own token, which the token plugin knows as
        // user 8: the token did not set the current user.
        unset($GLOBALS['__wp_test_app_password']);
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer attacker-token';

        self::assertFalse($this->verdict(static fn (): int => 8), 'The token names another user than the current one.');
        self::assertFalse($this->verdict(static fn (): mixed => true), 'A check that names no user confirms nothing.');
        self::assertFalse($this->verdict(static fn (): int => 0));
        self::assertTrue($this->verdict(static fn (): int => 7), 'The token names the current user.');
    }

    #[Test]
    public function aForgedBearerWithAnAmbientCredentialIsCookieBased(): void
    {
        // Another credential (an SSO cookie, REMOTE_USER) resolved the user;
        // a page of another origin added the header. The token plugin did
        // not authenticate this request.
        unset($GLOBALS['__wp_test_app_password']);
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer x';
        $_SERVER['REMOTE_USER'] = 'editor';

        self::assertFalse($this->verdict());
        self::assertFalse($this->verdict(static fn (): ?int => null));
    }

    #[Test]
    public function theVerdictIsTheSameInThePermissionCallbackAndTheListener(): void
    {
        $authenticator = new WpAuthenticator(new NullLogger());
        $factory = new WpRequestFactory(false, $authenticator);
        $rest = new ConfigurableRestRequest();

        // The permission callback and the kernel's listener decide on the
        // request the REST kernel converts; a REST sub-request
        // (rest_do_request() inside a route) is its own WP_REST_Request,
        // converted by the same factory.
        $callback = $factory->fromRestRequest($rest);
        $listener = $factory->fromRestRequest($rest);
        $sub = $factory->fromRestRequest(new ConfigurableRestRequest());

        self::assertTrue($authenticator->isStateless($callback));
        self::assertTrue($authenticator->isStateless($listener));
        self::assertTrue($authenticator->isStateless($sub));
    }

    #[Test]
    public function aBatchItemWithAnApplicationPasswordIsStateless(): void
    {
        $authenticator = new WpAuthenticator(new NullLogger());
        $factory = new WpRequestFactory(false, $authenticator);

        // Each item of /batch/v1 is its own WP_REST_Request of the same
        // physical request.
        foreach ([new ConfigurableRestRequest(), new ConfigurableRestRequest(), new ConfigurableRestRequest()] as $item) {
            self::assertTrue($authenticator->isStateless($factory->fromRestRequest($item)));
        }
    }

    #[Test]
    public function aHeaderAloneIsNeverStateless(): void
    {
        unset($GLOBALS['__wp_test_app_password']);

        foreach (['Basic YWRtaW46c2VjcmV0', 'Bearer x', 'bearer x', 'Token x'] as $header) {
            $_SERVER['HTTP_AUTHORIZATION'] = $header;
            self::assertFalse($this->verdict(), $header);
        }

        // Nobody logged in, with the header: never stateless either.
        $GLOBALS['__wp_test_logged_in'] = false;
        $GLOBALS['__wp_test_user_id'] = 0;
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer x';
        self::assertFalse($this->verdict(static fn (): int => 7));
    }

    #[Test]
    public function anAmbientCredentialWithAHeaderIsCookieBased(): void
    {
        unset($GLOBALS['__wp_test_app_password']);
        $_SERVER['PHP_AUTH_USER'] = 'editor';
        $_SERVER['PHP_AUTH_PW'] = 'server-basic';
        $_SERVER['HTTP_AUTHORIZATION'] = 'Basic ZWRpdG9yOnNlcnZlci1iYXNpYw==';

        self::assertFalse($this->verdict());
    }

    #[Test]
    public function adminAndFrontAreNeverStateless(): void
    {
        $GLOBALS['__wp_test_serving_rest'] = false;
        $authenticator = new WpAuthenticator(new NullLogger(), static fn (): int => 7);
        $factory = new WpRequestFactory(false, $authenticator);
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer opaque-token';

        self::assertFalse($authenticator->isStateless($factory->fromGlobals(WpSurface::Admin)));
        self::assertFalse($authenticator->isStateless($factory->fromGlobals(WpSurface::Front)));
    }

    #[Test]
    public function anonymousIsNeverStateless(): void
    {
        $GLOBALS['__wp_test_logged_in'] = false;
        $GLOBALS['__wp_test_user_id'] = 0;

        self::assertFalse($this->verdict());
    }

    #[Test]
    public function aLoginCookieWithAHeaderIsCookieBased(): void
    {
        if (!\defined('LOGGED_IN_COOKIE')) {
            \define('LOGGED_IN_COOKIE', 'wordpress_logged_in_test');
        }

        $_COOKIE[LOGGED_IN_COOKIE] = 'editor|1|token|hmac';
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer opaque-token';

        self::assertFalse($this->verdict(), 'An application password with a login cookie is cookie-based.');
        self::assertFalse($this->verdict(static fn (): int => 7), 'A confirmed bearer with a login cookie is cookie-based.');
    }

    #[Test]
    public function theVerdictIgnoresTheRequestObject(): void
    {
        $authenticator = new WpAuthenticator(new NullLogger());
        $factory = new WpRequestFactory(false, $authenticator);

        // The client fills the request's headers, cookies, query and
        // attributes; the verdict is computed once from the physical request.
        $claiming = $factory->fromRestRequest(new ConfigurableRestRequest());
        $claiming->headers->set('Cookie', 'wordpress_logged_in_x=forged');
        $claiming->cookies->set('wordpress_logged_in_x', 'forged');
        $claiming->attributes->set('_stateless', false);
        self::assertTrue($authenticator->isStateless($claiming));

        // Computed once per process: a later change of the physical request
        // changes nothing for this authenticator.
        unset($GLOBALS['__wp_test_app_password']);
        self::assertTrue($authenticator->isStateless($factory->fromRestRequest(new ConfigurableRestRequest())));
        self::assertFalse($this->verdict());
    }

    /**
     * The verdict of a new authenticator for a request its factory built
     * from the physical request.
     *
     * @param null|Closure(): ?int $bearerTokenCheck
     */
    private function verdict(?Closure $bearerTokenCheck = null): bool
    {
        $authenticator = new WpAuthenticator(new NullLogger(), $bearerTokenCheck);

        return $authenticator->isStateless((new WpRequestFactory(false, $authenticator))->fromRestRequest(new ConfigurableRestRequest()));
    }
}
