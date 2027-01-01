<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Http\Session;

use Middag\Framework\Http\Session\HostSession;
use Middag\WordPress\Http\Auth\WpAuthenticator;
use Middag\WordPress\Http\Session\WpSessionStorage;
use Middag\WordPress\Runtime\WpComponentContext;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Attribute\AttributeBag;
use Symfony\Component\HttpFoundation\Session\Flash\FlashBag;
use Symfony\Component\HttpFoundation\Session\Flash\FlashBagInterface;
use WP_Session_Tokens;

/**
 * The session storage on the real WordPress of the suite, in process: the
 * request is a web request of `$this->stack` (the SAPI is given as `fpm-fcgi`),
 * the user and the logged-in cookie are WordPress's own, and the stores are
 * the real user meta and transients.
 */
abstract class SessionTestCase extends TestCase
{
    protected const string COMPONENT = 'session-test';

    /** @var array<string, int> login => id */
    protected static array $users = [];

    protected RequestStack $stack;

    protected bool $headersSent = false;

    /** @var list<string> the Set-Cookie lines the storage sent itself */
    protected array $sent = [];

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::$users = [];

        foreach (['alice', 'bob'] as $name) {
            $login = 'session_' . $name . '_' . substr(md5(static::class), 0, 6);
            $id = wp_insert_user(['user_login' => $login, 'user_pass' => wp_generate_password(), 'user_email' => $login . '@session.example.org', 'role' => 'subscriber']);
            self::assertIsInt($id);
            self::$users[$name] = $id;
        }
    }

    public static function tearDownAfterClass(): void
    {
        require_once ABSPATH . 'wp-admin/includes/user.php';

        foreach (self::$users as $id) {
            wp_delete_user($id);
        }

        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->stack = new RequestStack();
        $this->headersSent = false;
        $this->sent = [];
        $this->signOut();
    }

    protected function tearDown(): void
    {
        global $wpdb;

        // Every session record the test wrote goes.
        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->usermeta} WHERE meta_key LIKE %s", $wpdb->esc_like('_middaglib_session_') . '%'));
        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", $wpdb->esc_like('_transient_middaglib_s') . '%', $wpdb->esc_like('_transient_timeout_middaglib_s') . '%'));
        wp_cache_flush();
        $this->signOut();
        remove_all_filters('wp_doing_cron');
        remove_all_filters('home_url');
        unset($_SERVER['HTTPS']);
        parent::tearDown();
    }

    /**
     * @param array<string, mixed> $arguments named constructor arguments that replace the defaults
     */
    protected function storage(string $component = self::COMPONENT, array $arguments = []): WpSessionStorage
    {
        return new WpSessionStorage(...array_merge([
            'component' => new WpComponentContext($component, '1.0.0'),
            'requests' => $this->stack,
            'authenticator' => new WpAuthenticator(new NullLogger()),
            'logger' => new NullLogger(),
            'sapi' => 'fpm-fcgi',
            'headersSent' => fn (): bool => $this->headersSent,
            'sendHeader' => function (string $line): void {
                $this->sent[] = $line;
            },
        ], $arguments));
    }

    /**
     * A session as the framework builds it: a `HostSession` with the plugin's bag keys.
     */
    protected function session(WpSessionStorage $storage, string $component = self::COMPONENT, ?FlashBagInterface $flashes = null): HostSession
    {
        return new HostSession(
            $storage,
            new AttributeBag(WpSessionStorage::bagKey($component, 'attributes')),
            $flashes ?? new FlashBag(WpSessionStorage::bagKey($component, 'flashes')),
        );
    }

    /**
     * A new main request on the stack, the one before it gone.
     *
     * @param array<string, string> $cookies
     */
    protected function visit(array $cookies = [], string $method = 'GET'): Request
    {
        while ($this->stack->pop() instanceof Request) {
            // Empty the stack: the visit is the new main request.
        }

        $request = Request::create('https://example.org/page', $method, cookies: $cookies);
        $this->stack->push($request);

        return $request;
    }

    /**
     * Logs a user in as WordPress does: a session token, the logged-in
     * cookie that carries it, and the current user. Returns the token.
     */
    protected function signIn(string $name): string
    {
        $id = self::$users[$name];
        $expiration = time() + DAY_IN_SECONDS;
        $token = WP_Session_Tokens::get_instance($id)->create($expiration);
        $_COOKIE[LOGGED_IN_COOKIE] = wp_generate_auth_cookie($id, $expiration, 'logged_in', $token);
        wp_set_current_user($id);

        return $token;
    }

    protected function signOut(): void
    {
        unset($_COOKIE[LOGGED_IN_COOKIE]);
        wp_set_current_user(0);
    }

    /**
     * The decoded record of a logged-in session, read from the database.
     *
     * @return null|array<string, mixed>
     */
    protected function loggedInRecord(string $name, string $token, string $component = self::COMPONENT): ?array
    {
        wp_cache_delete(self::$users[$name], 'user_meta');
        $raw = get_user_meta(self::$users[$name], WpSessionStorage::metaKey($component, $token), true);

        return \is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
    }

    /**
     * The decoded record of an anonymous session.
     *
     * @return null|array<string, mixed>
     */
    protected function anonymousRecord(string $id, string $component = self::COMPONENT): ?array
    {
        $raw = get_transient(WpSessionStorage::transientName($component, $id));

        return \is_string($raw) ? json_decode($raw, true) : null;
    }

    /**
     * The id an anonymous cookie value carries.
     */
    protected function idOf(string $cookieValue): string
    {
        return explode('.', $cookieValue)[0];
    }

    protected function cookieName(string $component = self::COMPONENT): string
    {
        return '_middaglib_sid_' . WpSessionStorage::componentHash($component);
    }
}
