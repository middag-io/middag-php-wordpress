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

use InvalidArgumentException;
use LogicException;
use Middag\Framework\Http\Contract\AuthenticatorInterface;
use Middag\WordPress\Exception\WordPressAdapterException;
use Middag\WordPress\Http\Auth\WpAuthenticator;
use Middag\WordPress\Http\WpRequestFactory;
use Middag\WordPress\Http\WpSurface;
use PhpToken;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\DoesNotPerformAssertions;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use ReflectionMethod;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use WP_Error;
use WP_User;

require_once __DIR__ . '/../../stubs/wp-request-stubs.php';

/**
 * WP-008, rule 7.
 *
 * @internal
 */
final class WpAuthenticatorTest extends TestCase
{
    protected function setUp(): void
    {
        unset($GLOBALS['__wp_test_logged_in'], $GLOBALS['__wp_test_user_id'], $GLOBALS['__wp_test_current_user'], $GLOBALS['__wp_test_multisite'], $GLOBALS['__wp_test_blog_members'], $GLOBALS['__wp_test_super_admins'], $GLOBALS['__wp_test_set_user']);
    }

    protected function tearDown(): void
    {
        $this->setUp();
    }

    #[Test]
    public function implementsTheFrameworkInterface(): void
    {
        self::assertInstanceOf(AuthenticatorInterface::class, new WpAuthenticator(new NullLogger()));
        self::assertSame('?int', (string) (new ReflectionMethod(WpAuthenticator::class, 'id'))->getReturnType());
    }

    #[Test]
    public function idIsNullForAnonymous(): void
    {
        self::assertNull((new WpAuthenticator(new NullLogger()))->id());
        self::assertNull((new WpAuthenticator(new NullLogger()))->user());
    }

    #[Test]
    public function userHasNoSecretField(): void
    {
        $this->logIn(7);
        $user = new WP_User(7);
        $user->user_login = 'ada';
        $user->display_name = 'Ada';
        $user->user_email = 'ada@example.com';
        $user->user_pass = 'hash';
        $user->roles = ['editor'];
        $GLOBALS['__wp_test_current_user'] = $user;

        self::assertSame(['id' => 7, 'login' => 'ada', 'display_name' => 'Ada', 'email' => 'ada@example.com', 'roles' => ['editor']], (new WpAuthenticator(new NullLogger()))->user());
    }

    #[Test]
    public function checkIsTrueOnlyForARealUser(): void
    {
        $this->logIn(7);

        self::assertTrue((new WpAuthenticator(new NullLogger()))->check());
        self::assertSame(7, (new WpAuthenticator(new NullLogger()))->id());
    }

    #[Test]
    public function theLoggedOutUserIsNotAuthenticated(): void
    {
        self::assertFalse((new WpAuthenticator(new NullLogger()))->check());

        // Logged in with user 0 is not a real user.
        $GLOBALS['__wp_test_logged_in'] = true;
        $GLOBALS['__wp_test_user_id'] = 0;
        self::assertFalse((new WpAuthenticator(new NullLogger()))->check());
    }

    #[Test]
    public function aNonMemberIsNotAuthenticatedOnMultisite(): void
    {
        $this->logIn(7);
        $GLOBALS['__wp_test_multisite'] = true;
        $GLOBALS['__wp_test_blog_members'] = [8];

        self::assertFalse((new WpAuthenticator(new NullLogger()))->check());
    }

    #[Test]
    public function aSuperAdminIs(): void
    {
        $this->logIn(7);
        $GLOBALS['__wp_test_multisite'] = true;
        $GLOBALS['__wp_test_blog_members'] = [];
        $GLOBALS['__wp_test_super_admins'] = [7];

        self::assertTrue((new WpAuthenticator(new NullLogger()))->check());
    }

    #[Test]
    #[DoesNotPerformAssertions]
    public function loginAndLogoutThrow(): void
    {
        foreach ([static fn () => (new WpAuthenticator(new NullLogger()))->login(1), static fn () => (new WpAuthenticator(new NullLogger()))->logout()] as $call) {
            try {
                $call();
                self::fail('WordPress owns the session.');
            } catch (LogicException) {
            }
        }
    }

    #[Test]
    #[DoesNotPerformAssertions]
    public function endAllSessionsRefusesWhatIsNotAUserId(): void
    {
        foreach ([0, -7, '', '0', '7abc', 'ada', "7\n"] as $id) {
            try {
                (new WpAuthenticator(new NullLogger()))->endAllSessions($id);
                self::fail('Accepted ' . var_export($id, true));
            } catch (InvalidArgumentException) {
            }
        }
    }

    #[Test]
    public function loginPathIsTheLoginUrl(): void
    {
        self::assertSame(wp_login_url(), (new WpAuthenticator(new NullLogger()))->loginPath());
        self::assertSame(wp_login_url(), (new WpAuthenticator(new NullLogger(), requests: new RequestStack()))->loginPath(), 'no request');
    }

    #[Test]
    #[DataProvider('requestedPages')]
    public function loginPathBringsTheUserBackToThePageThatWasAsked(Request $request, ?string $target): void
    {
        $requests = new RequestStack();
        $requests->push($request);

        self::assertSame(wp_login_url($target ?? ''), (new WpAuthenticator(new NullLogger(), requests: $requests))->loginPath());
    }

    /**
     * @return iterable<string, array{Request, ?string}>
     */
    public static function requestedPages(): iterable
    {
        yield 'a page, with its query and without its host' => [Request::create('https://evil.test/orders/42?tab=items'), '/orders/42?tab=items'];

        yield 'an Inertia visit' => [Request::create('/orders/42', server: ['HTTP_X_INERTIA' => 'true', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']), '/orders/42'];

        yield 'a form' => [Request::create('/orders/42', 'POST'), null];

        yield 'a script' => [Request::create('/orders/42', server: ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']), null];

        yield 'an address that would leave the site' => [new Request(server: ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '//evil.test/orders']), null];
    }

    #[Test]
    public function readsTheResolvedUserAndNeverSetsOne(): void
    {
        $saved = [$_SERVER, $_COOKIE];
        $GLOBALS['__wp_test_did_action'] = ['init' => 1];
        $GLOBALS['__wp_test_options'] = ['home' => 'https://example.test', 'siteurl' => 'https://example.test'];
        $GLOBALS['__wp_test_set_user'] = [];

        try {
            // The user WordPress resolved for the request (cookie, application
            // password or a token plugin on determine_current_user).
            $this->logIn(7);
            $user = new WP_User(7);
            $user->user_login = 'ada';
            $GLOBALS['__wp_test_current_user'] = $user;
            $_SERVER = ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/wp-json/acme/v1/items'];
            $_COOKIE = [];
            $authenticator = new WpAuthenticator(new NullLogger());

            self::assertTrue($authenticator->check());
            self::assertSame(7, $authenticator->id());
            self::assertSame('ada', $authenticator->user()['login'] ?? null);
            $authenticator->isStateless((new WpRequestFactory(false, $authenticator))->fromGlobals(WpSurface::Rest));
            $authenticator->assertKnownHostState();

            // WordPress changes its current user: the authenticator follows it
            // and keeps no user of its own.
            $this->logIn(9);
            $GLOBALS['__wp_test_current_user'] = new WP_User(9);
            self::assertSame(9, $authenticator->id());
            $GLOBALS['__wp_test_logged_in'] = false;
            $GLOBALS['__wp_test_user_id'] = 0;
            self::assertNull($authenticator->id());

            // No call set a user.
            self::assertSame([], $GLOBALS['__wp_test_set_user']);
        } finally {
            [$_SERVER, $_COOKIE] = $saved;
            unset($GLOBALS['__wp_test_did_action'], $GLOBALS['__wp_test_options']);
        }

        // Nothing in the class calls wp_set_current_user() or the filter
        // WordPress resolves the user on.
        $calls = [];

        foreach (PhpToken::tokenize((string) file_get_contents(\dirname(__DIR__, 3) . '/src/Http/Auth/WpAuthenticator.php')) as $token) {
            if ($token->is([\T_STRING, \T_NAME_FULLY_QUALIFIED, \T_CONSTANT_ENCAPSED_STRING]) && \in_array(trim(ltrim($token->text, '\\'), '\'"'), ['wp_set_current_user', 'setup_userdata', 'wp_set_auth_cookie', 'determine_current_user', 'set_current_user'], true)) {
                $calls[] = $token->text . ':' . $token->line;
            }
        }

        self::assertSame([], $calls);
    }

    #[Test]
    public function eachListedHostErrorCodeIsNotAuthenticated(): void
    {
        $this->logIn(7);

        foreach (WpAuthenticator::NOT_AUTHENTICATED_CODES as $code) {
            foreach (['recorded', 'application password'] as $source) {
                $authenticator = new WpAuthenticator(new NullLogger());
                $this->hostError($authenticator, $source, new WP_Error($code));

                self::assertFalse($authenticator->check(), $code . ' ' . $source);
                self::assertNull($authenticator->id(), $code . ' ' . $source);
                unset($GLOBALS['wp_rest_application_password_status']);
            }
        }

        self::assertTrue((new WpAuthenticator(new NullLogger()))->check(), 'no error recorded');
    }

    #[Test]
    public function anyOtherHostErrorCodeThrows(): void
    {
        $this->logIn(7);

        foreach (['recorded', 'application password'] as $source) {
            $authenticator = new WpAuthenticator(new NullLogger());
            $this->hostError($authenticator, $source, new WP_Error('acme_token_revoked'));

            try {
                $authenticator->check();
                self::fail('An unknown host error code was read as a state: ' . $source);
            } catch (WordPressAdapterException $wordPressAdapterException) {
                self::assertStringContainsString('acme_token_revoked', $wordPressAdapterException->getMessage());
            } finally {
                unset($GLOBALS['wp_rest_application_password_status']);
            }
        }

        // A result that is not an error is not a host error.
        $authenticator = new WpAuthenticator(new NullLogger());
        self::assertTrue($authenticator->recordAuthenticationResult(true));
        self::assertTrue($authenticator->check());
    }

    private function hostError(WpAuthenticator $authenticator, string $source, WP_Error $error): void
    {
        if ($source === 'recorded') {
            self::assertSame($error, $authenticator->recordAuthenticationResult($error));

            return;
        }

        $GLOBALS['wp_rest_application_password_status'] = $error;
    }

    private function logIn(int $id): void
    {
        $GLOBALS['__wp_test_logged_in'] = true;
        $GLOBALS['__wp_test_user_id'] = $id;
    }
}
