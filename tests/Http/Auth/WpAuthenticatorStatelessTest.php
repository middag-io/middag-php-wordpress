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

use Middag\WordPress\Http\Auth\WpAuthenticator;
use Middag\WordPress\Http\WpRequestFactory;
use Middag\WordPress\Http\WpSurface;
use Middag\WordPress\Tests\Http\ConfigurableRestRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

require_once __DIR__ . '/../../stubs/wp-request-stubs.php';

/**
 * WP-008, rule 7: the stateless verdict is answered only for a request the
 * factory built from the physical request.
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
        unset($GLOBALS['__wp_test_did_action'], $GLOBALS['__wp_test_options'], $GLOBALS['__wp_test_serving_rest'], $GLOBALS['__wp_test_app_password'], $GLOBALS['__wp_test_logged_in'], $GLOBALS['__wp_test_user_id']);
    }

    #[Test]
    public function aRequestTheFactoryDidNotBuildIsNotStateless(): void
    {
        $authenticator = new WpAuthenticator();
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
        self::assertFalse((new WpAuthenticator())->isStateless($built));
    }
}
