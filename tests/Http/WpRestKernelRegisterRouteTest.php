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

use LogicException;
use Middag\Framework\Http\Attribute\Auth;
use Middag\WordPress\Http\WpRestKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use WP_Error;
use WP_REST_Server;

/**
 * WP-008, rule 19: `registerRoute()` reads the requirements first and
 * registers nothing when a declared port is missing.
 *
 * @internal
 */
#[CoversClass(WpRestKernel::class)]
final class WpRestKernelRegisterRouteTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['__wp_test_rest_routes'] = [];
        $GLOBALS['__wp_test_did_action'] = ['init' => 1];
        $GLOBALS['__wp_test_options'] = ['home' => 'https://example.test', 'siteurl' => 'https://example.test'];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__wp_test_rest_routes'], $GLOBALS['__wp_test_filters'], $GLOBALS['__wp_test_did_action'], $GLOBALS['__wp_test_options'], $GLOBALS['__wp_test_logged_in'], $GLOBALS['__wp_test_user_id']);
    }

    #[Test]
    public function failsClosedAndNamesTheRoute(): void
    {
        try {
            RestKernelHarness::kernel(withChecker: false)->registerRoute('acme/v1', '/items', ['GET'], RegisterRouteController::class, 'capability');
            self::fail('A capability route was registered without a capability checker.');
        } catch (LogicException $logicException) {
            self::assertStringContainsString('acme/v1/items', $logicException->getMessage());
            self::assertStringContainsString(RegisterRouteController::class . '::capability()', $logicException->getMessage());
            self::assertStringContainsString('capability checker', $logicException->getMessage());
        }

        self::assertSame([], $GLOBALS['__wp_test_rest_routes']);
    }

    #[Test]
    public function loginTrueWithoutAnAuthenticatorNeverAnswers200(): void
    {
        $kernel = RestKernelHarness::kernel(withAuthenticator: false);

        try {
            $kernel->registerRoute('acme/v1', '/me', ['GET'], RegisterRouteController::class, 'loginOnly');
            self::fail('A login route was registered without an authenticator.');
        } catch (LogicException $logicException) {
            self::assertStringContainsString(RegisterRouteController::class . '::loginOnly()', $logicException->getMessage());
            self::assertStringContainsString('authenticator', $logicException->getMessage());
        }

        self::assertSame([], $GLOBALS['__wp_test_rest_routes']);

        // Even called directly, the gate without an authenticator never
        // grants a route that requires login, for any caller.
        foreach ([false, true] as $loggedIn) {
            $GLOBALS['__wp_test_logged_in'] = $loggedIn;
            $GLOBALS['__wp_test_user_id'] = $loggedIn ? 7 : 0;

            $result = $kernel->authorize(RegisterRouteController::class, 'loginOnly', new ConfigurableRestRequest());

            self::assertInstanceOf(WP_Error::class, $result);
            self::assertSame(['status' => 401, 'error' => 'unauthorized'], $result->get_error_data());
        }
    }

    #[Test]
    public function anActionThatDoesNotExistIsRefused(): void
    {
        $this->expectException(LogicException::class);

        RestKernelHarness::kernel()->registerRoute('acme/v1', '/x', ['GET'], RegisterRouteController::class, 'missing');
    }

    #[Test]
    public function aPublicRouteRegistersWithoutAnyPort(): void
    {
        RestKernelHarness::kernel(withAuthenticator: false, withChecker: false)->registerRoute('acme/v1', '/ping', [], RegisterRouteController::class, 'open');

        self::assertSame(WP_REST_Server::ALLMETHODS, $GLOBALS['__wp_test_rest_routes'][0]['args']['methods']);
    }
}

/**
 * @internal
 */
final class RegisterRouteController
{
    #[Auth(capabilities: ['items.view'])]
    public function capability(): void {}

    #[Auth]
    public function loginOnly(): void {}

    #[Auth(login: false)]
    public function open(): void {}
}
