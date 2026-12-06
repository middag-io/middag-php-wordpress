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

use Middag\Framework\Http\Attribute\Auth;
use Middag\WordPress\Http\Auth\WpAuthenticator;
use Middag\WordPress\Http\WpRequestFactory;
use Middag\WordPress\Http\WpRestKernel;
use Middag\WordPress\Tests\Http\ConfigurableRestRequest;
use Middag\WordPress\Tests\Http\RestKernelHarness;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use WP_Error;

require_once __DIR__ . '/../stubs/wp-request-stubs.php';

/**
 * WP-008, rules 12 to 14: on REST only the authenticator says which request
 * is stateless; nothing the client sends claims it.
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
        $authenticator = new WpAuthenticator();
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
        $validated = new WpAuthenticator();
        self::assertTrue($validated->isStateless((new WpRequestFactory(false, $validated))->fromRestRequest($this->claimingRequest())));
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
