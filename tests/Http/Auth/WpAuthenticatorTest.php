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

use LogicException;
use Middag\Framework\Http\Contract\AuthenticatorInterface;
use Middag\WordPress\Exception\WordPressAdapterException;
use Middag\WordPress\Http\Auth\WpAuthenticator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DoesNotPerformAssertions;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use ReflectionMethod;
use WP_Error;
use WP_User;

/**
 * WP-008, rule 7.
 *
 * @internal
 */
#[CoversClass(WpAuthenticator::class)]
final class WpAuthenticatorTest extends TestCase
{
    protected function setUp(): void
    {
        unset($GLOBALS['__wp_test_logged_in'], $GLOBALS['__wp_test_user_id'], $GLOBALS['__wp_test_current_user'], $GLOBALS['__wp_test_multisite'], $GLOBALS['__wp_test_blog_members'], $GLOBALS['__wp_test_super_admins']);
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
    public function loginPathIsTheLoginUrl(): void
    {
        self::assertSame(wp_login_url(), (new WpAuthenticator(new NullLogger()))->loginPath());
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
