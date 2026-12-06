<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Http\Session;

use Middag\WordPress\Http\Session\WpSessionGarbageCollector;
use Middag\WordPress\Http\Session\WpSessionHooks;
use Middag\WordPress\Http\Session\WpSessionStorage;
use Middag\WordPress\Runtime\WpComponentContext;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use WP_Session_Tokens;
use WP_User;

/**
 * WordPress's login and logout rotate the session (WP-013, "Rotation at
 * login and logout"), on the real `wp_signon()` actions, `wp_set_auth_cookie()`
 * and `wp_logout()`.
 *
 * @internal
 */
#[CoversClass(WpSessionHooks::class)]
#[CoversClass(WpSessionStorage::class)]
final class WpSessionHooksTest extends SessionTestCase
{
    private const array ACTIONS = ['wp_login', 'set_logged_in_cookie', 'wp_logout'];

    /** @var array<string, mixed> */
    private array $saved = [];

    private WpSessionStorage $subject;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (self::ACTIONS as $action) {
            $this->saved[$action] = isset($GLOBALS['wp_filter'][$action]) ? clone $GLOBALS['wp_filter'][$action] : null;
            remove_all_actions($action);
        }

        add_filter('send_auth_cookies', '__return_false');
        $this->subject = $this->storage();
        (new WpSessionHooks(fn (): WpSessionStorage => $this->subject))->register();
    }

    protected function tearDown(): void
    {
        remove_filter('send_auth_cookies', '__return_false');

        foreach ($this->saved as $action => $hook) {
            remove_all_actions($action);

            if ($hook !== null) {
                $GLOBALS['wp_filter'][$action] = $hook;
            }
        }

        parent::tearDown();
    }

    #[Test]
    public function wpLoginExpiresTheAnonymousCookie(): void
    {
        $this->visit();
        $this->session($this->subject)->set('note', 'anonymous');
        $this->subject->save();
        self::assertNotNull($this->subject->pendingCookie());

        do_action('wp_login', 'alice', $this->user('alice'));

        self::assertCount(1, $this->sent);
        self::assertMatchesRegularExpression('/^' . preg_quote($this->cookieName(), '/') . '=deleted; expires=[^;]+ GMT; Max-Age=0; path=\/; httponly; samesite=lax$/', $this->sent[0]);
    }

    #[Test]
    public function setLoggedInCookieExpiresItForAProgrammaticLogin(): void
    {
        $this->visit();

        wp_set_auth_cookie(self::$users['alice']);

        self::assertCount(1, $this->sent, 'wp_set_auth_cookie() fires set_logged_in_cookie, never wp_login');
        self::assertStringStartsWith($this->cookieName() . '=deleted;', $this->sent[0]);
    }

    #[Test]
    public function wpLogoutDeletesTheEndedRow(): void
    {
        $this->visit();
        $kept = $this->signIn('alice');
        $this->session($this->subject)->set('note', 'other device');
        $this->subject->save();

        $this->visit();
        $ended = $this->signIn('alice');
        $this->session($this->subject)->set('note', 'this device');
        $this->subject->save();
        self::assertNotNull($this->loggedInRecord('alice', $ended));

        wp_logout();

        self::assertNull($this->loggedInRecord('alice', $ended), 'the row of the session that ended is gone');
        self::assertSame('other device', $this->loggedInRecord('alice', $kept)['data'][WpSessionStorage::bagKey(self::COMPONENT, 'attributes')]['note'] ?? null);
    }

    #[Test]
    public function theOldTokenIsStillReadableAtWpLogout(): void
    {
        $this->visit();
        $token = $this->signIn('alice');
        $seen = [];
        $probe = static function (int $userId) use (&$seen): void {
            $seen = [$userId, wp_get_session_token(), WP_Session_Tokens::get_instance($userId)->get(wp_get_session_token()), get_current_user_id()];
        };
        add_action('wp_logout', $probe, 1);

        wp_logout();

        self::assertSame([self::$users['alice'], $token, null, 0], $seen, 'WordPress destroyed the token and the user, the cookie still carries the token');
    }

    #[Test]
    public function anonymousDataIsNotMigrated(): void
    {
        // An anonymous visitor (or a planted id) holds data; the login happens
        // in the same request, then the product writes.
        $this->visit();
        $session = $this->session($this->subject);
        $session->set('planted', 'yes');

        $this->subject->save();
        $value = (string) $this->subject->pendingCookie()?->getValue();

        $this->visit([$this->cookieName() => $value]);
        self::assertSame('yes', $session->get('planted'));
        $token = $this->signIn('alice');
        do_action('wp_login', 'alice', $this->user('alice'));
        $session->set('after', 'login');
        $this->subject->save();

        self::assertNull($session->get('planted'), 'the logged-in session does not see the anonymous data');
        self::assertSame(['after' => 'login'], $this->loggedInRecord('alice', $token)['data'][WpSessionStorage::bagKey(self::COMPONENT, 'attributes')] ?? null);
        self::assertSame(['planted' => 'yes'], $this->anonymousRecord($this->idOf($value))['data'][WpSessionStorage::bagKey(self::COMPONENT, 'attributes')] ?? null, 'the anonymous record got nothing of the login');
        self::assertNull($this->subject->pendingCookie(), 'no anonymous cookie rides after the login');

        // A login no hook announced (a plugin that only sets the current
        // user): the anonymous state is not written either.
        $this->signOut();
        $this->visit([$this->cookieName() => $value]);
        $silent = $this->storage();
        $quiet = $this->session($silent);
        self::assertSame('yes', $quiet->get('planted'));
        $quiet->set('during', 'the login');
        wp_set_current_user(self::$users['bob']);
        $silent->save();

        self::assertSame(['planted' => 'yes'], $this->anonymousRecord($this->idOf($value))['data'][WpSessionStorage::bagKey(self::COMPONENT, 'attributes')] ?? null);
        self::assertNull($silent->pendingCookie());

        // A logout no hook announced: the ended login's row is not written again.
        $this->visit();
        $ended = $this->signIn('alice');
        $loggedIn = $this->storage();
        $this->session($loggedIn)->set('note', 'before');
        $loggedIn->save();
        $this->visit();
        $writer = $this->session($loggedIn);
        $writer->set('note', 'after');
        WP_Session_Tokens::get_instance(self::$users['alice'])->destroy($ended);
        wp_set_current_user(0);
        $loggedIn->save();

        self::assertSame('before', $this->loggedInRecord('alice', $ended)['data'][WpSessionStorage::bagKey(self::COMPONENT, 'attributes')]['note'] ?? null);
    }

    #[Test]
    public function wpLoginAndSetLoggedInCookieReadNoRequestValue(): void
    {
        // No request, no cookie: the hooks still expire the cookie.
        do_action('wp_login', 'alice', $this->user('alice'));
        self::assertCount(1, $this->sent);

        // A request with a valid anonymous cookie: nothing of it is read.
        $this->visit();
        $this->session($this->subject)->set('note', 'x');
        $this->subject->save();
        $value = (string) $this->subject->pendingCookie()?->getValue();
        $this->visit([$this->cookieName() => $value]);
        $_COOKIE[$this->cookieName()] = $value;
        $reads = 0;
        $count = static function (string $sql) use (&$reads): string {
            $reads += str_contains($sql, 'middaglib') ? 1 : 0;

            return $sql;
        };
        add_filter('query', $count);

        do_action('wp_login', 'alice', $this->user('alice'));
        do_action('set_logged_in_cookie', 'cookie', 0, 0, self::$users['alice'], 'logged_in', 'token');

        remove_filter('query', $count);
        unset($_COOKIE[$this->cookieName()]);
        self::assertSame(0, $reads);
        self::assertFalse($this->subject->isStarted());
        self::assertCount(3, $this->sent);
    }

    #[Test]
    public function wpLogoutReadsOnlyTheLoggedInCookieThroughTheTokenFunction(): void
    {
        $this->visit();
        $token = $this->signIn('alice');
        $this->session($this->subject)->set('note', 'x');
        $this->subject->save();

        // A request on the stack that names another token is not read.
        $other = $this->visit([LOGGED_IN_COOKIE => wp_generate_auth_cookie(self::$users['alice'], time() + 3600, 'logged_in', 'another-token')]);
        $other->attributes->set('token', 'another-token');

        $logout = static function (int $userId): void {
            unset($userId);
        };
        add_action('wp_logout', $logout);
        do_action('wp_logout', self::$users['alice']);
        self::assertNull($this->loggedInRecord('alice', $token), 'the token came from the logged-in cookie through wp_get_session_token()');

        // Without the logged-in cookie the hook has no token and deletes nothing.
        $this->visit();
        $second = $this->signIn('alice');
        $this->session($this->subject)->set('note', 'y');
        $this->subject->save();
        unset($_COOKIE[LOGGED_IN_COOKIE]);
        do_action('wp_logout', self::$users['alice']);
        self::assertNotNull($this->loggedInRecord('alice', $second));
    }

    #[Test]
    public function theSweepRunsOnTheHookOfTheProduct(): void
    {
        $collector = new WpSessionGarbageCollector(new WpComponentContext(self::COMPONENT, '1.0.0'));
        (new WpSessionHooks(fn (): WpSessionStorage => $this->subject, $collector))->register();
        add_user_meta(self::$users['alice'], WpSessionStorage::metaKey(self::COMPONENT, 'swept'), wp_slash((string) json_encode(['v' => 1, 'exp' => time() - 60, 'created' => time() - 100, 'data' => []])));

        do_action($collector->hook());
        remove_all_actions($collector->hook());
        wp_clear_scheduled_hook($collector->hook());
        wp_cache_delete(self::$users['alice'], 'user_meta');

        self::assertSame('', get_user_meta(self::$users['alice'], WpSessionStorage::metaKey(self::COMPONENT, 'swept'), true), 'the action runs the sweep');
    }

    #[Test]
    public function aBootSchedulesTheSweepWhenNoActivationDid(): void
    {
        $collector = new WpSessionGarbageCollector(new WpComponentContext(self::COMPONENT, '1.0.0'));
        wp_clear_scheduled_hook($collector->hook());

        $scheduled = 0;
        $count = static function (mixed $event) use (&$scheduled, $collector): mixed {
            $scheduled += \is_object($event) && ($event->hook ?? null) === $collector->hook() ? 1 : 0;

            return $event;
        };
        add_filter('schedule_event', $count);

        try {
            // An update in place runs no activation hook: the boot schedules it.
            (new WpSessionHooks(fn (): WpSessionStorage => $this->subject, $collector))->register();
            $first = wp_get_scheduled_event($collector->hook());
            self::assertNotFalse($first);
            self::assertSame('daily', $first->schedule);

            // A later boot schedules nothing more.
            (new WpSessionHooks(fn (): WpSessionStorage => $this->subject, $collector))->register();
            self::assertSame(1, $scheduled);
        } finally {
            remove_filter('schedule_event', $count);
            remove_all_actions($collector->hook());
            wp_clear_scheduled_hook($collector->hook());
        }
    }

    private function user(string $name): WP_User
    {
        $user = get_user_by('id', self::$users[$name]);
        self::assertInstanceOf(WP_User::class, $user);

        return $user;
    }
}
