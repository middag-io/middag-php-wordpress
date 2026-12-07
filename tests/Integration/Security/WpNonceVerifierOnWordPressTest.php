<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Security;

use Middag\WordPress\Http\Auth\WpAuthenticator;
use Middag\WordPress\Http\WpRequestFactory;
use Middag\WordPress\Http\WpSurface;
use Middag\WordPress\Runtime\WpComponentContext;
use Middag\WordPress\Security\WpNonceVerifier;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;
use WP_Session_Tokens;

/**
 * WP-004, rule 8, and WP-008, rule 13, on a real WordPress: the nonce the
 * verifier hands out and checks is WordPress's own, bound to the action, the
 * user, the session token of the login cookie and the clock. A nonce of
 * another action, another user or an old login session is refused, and a
 * nonce stops validating after a new login, a change of user and 24 hours.
 * The same clauses on the stubs are in `Security\WpNonceVerifierTest`.
 *
 * @internal
 */
#[CoversClass(WpNonceVerifier::class)]
final class WpNonceVerifierOnWordPressTest extends TestCase
{
    /** @var array{first: int, second: int} */
    private static array $users = ['first' => 0, 'second' => 0];

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        foreach (array_keys(self::$users) as $name) {
            $id = wp_insert_user([
                'user_login' => 'nonce_' . $name . '_' . bin2hex(random_bytes(3)),
                'user_pass' => wp_generate_password(),
                'user_email' => $name . '-' . bin2hex(random_bytes(3)) . '@nonce.example.org',
                'role' => 'subscriber',
            ]);
            self::assertIsInt($id);
            self::$users[$name] = $id;
        }
    }

    public static function tearDownAfterClass(): void
    {
        require_once ABSPATH . 'wp-admin/includes/user.php';

        foreach (self::$users as $id) {
            WP_Session_Tokens::get_instance($id)->destroy_all();
            wp_delete_user($id);
        }

        parent::tearDownAfterClass();
    }

    protected function tearDown(): void
    {
        unset($_COOKIE[LOGGED_IN_COOKIE]);
        wp_set_current_user(0);
    }

    #[Test]
    public function aNonceOfAnotherActionIsRefused(): void
    {
        $this->logIn('first');

        foreach ([WpSurface::Admin, WpSurface::Front] as $surface) {
            self::assertTrue($this->valid($surface, wp_create_nonce('acme:middag')), $surface->value);
            self::assertFalse($this->valid($surface, wp_create_nonce('acme:delete_order')), $surface->value);
            self::assertFalse($this->valid($surface, wp_create_nonce('middag')), $surface->value);
            self::assertFalse($this->valid($surface, wp_create_nonce('wp_rest')), $surface->value);
        }

        self::assertTrue($this->valid(WpSurface::Rest, wp_create_nonce('wp_rest')));
        self::assertFalse($this->valid(WpSurface::Rest, wp_create_nonce('acme:middag')));
    }

    #[Test]
    public function aNonceOfAnotherUserIsRefused(): void
    {
        // The attacker's own nonces, made in their own login session.
        $this->logIn('second');
        $page = wp_create_nonce('acme:middag');
        $rest = wp_create_nonce('wp_rest');

        $this->logIn('first');
        self::assertFalse($this->valid(WpSurface::Admin, $page));
        self::assertFalse($this->valid(WpSurface::Rest, $rest));

        // The nonce of the logged-out visitor is not the user's either.
        $session = $_COOKIE[LOGGED_IN_COOKIE];
        unset($_COOKIE[LOGGED_IN_COOKIE]);
        wp_set_current_user(0);
        $anonymous = wp_create_nonce('acme:middag');
        $_COOKIE[LOGGED_IN_COOKIE] = $session;
        wp_set_current_user(self::$users['first']);
        self::assertFalse($this->valid(WpSurface::Admin, $anonymous));
    }

    #[Test]
    public function aNonceOfAnOldSessionIsRefused(): void
    {
        // The same user in another login session (another browser).
        $this->logIn('first');
        $old = wp_create_nonce('acme:middag');
        $oldRest = wp_create_nonce('wp_rest');

        $this->logIn('first');
        self::assertFalse($this->valid(WpSurface::Admin, $old));
        self::assertFalse($this->valid(WpSurface::Rest, $oldRest));
        self::assertTrue($this->valid(WpSurface::Admin, wp_create_nonce('acme:middag')));
    }

    #[Test]
    public function aNonceStopsValidatingAfterANewLogin(): void
    {
        $token = $this->logIn('first');
        $nonce = $this->verifier()->getToken($this->request(WpSurface::Admin, null), 'middag');
        $rest = $this->verifier()->getToken($this->request(WpSurface::Rest, null), 'middag');
        self::assertTrue($this->valid(WpSurface::Admin, $nonce));
        self::assertTrue($this->valid(WpSurface::Rest, $rest));

        // The user logs out and in again: WordPress destroys the session and
        // issues a new token in a new login cookie.
        WP_Session_Tokens::get_instance(self::$users['first'])->destroy($token);
        $this->logIn('first');

        self::assertFalse($this->valid(WpSurface::Admin, $nonce));
        self::assertFalse($this->valid(WpSurface::Rest, $rest));
    }

    #[Test]
    public function aNonceStopsValidatingForAnotherUser(): void
    {
        $this->logIn('first');
        $nonce = $this->verifier()->getToken($this->request(WpSurface::Admin, null), 'middag');
        $rest = $this->verifier()->getToken($this->request(WpSurface::Rest, null), 'middag');

        // Another user logs in in the same browser.
        $this->logIn('second');
        self::assertFalse($this->valid(WpSurface::Admin, $nonce));
        self::assertFalse($this->valid(WpSurface::Rest, $rest));

        // Logged out.
        unset($_COOKIE[LOGGED_IN_COOKIE]);
        wp_set_current_user(0);
        self::assertFalse($this->valid(WpSurface::Admin, $nonce));
    }

    #[Test]
    public function aNonceStopsValidatingAfter24Hours(): void
    {
        $this->logIn('first');
        $action = 'acme:middag';
        self::assertSame(DAY_IN_SECONDS, apply_filters('nonce_life', DAY_IN_SECONDS, $action), 'the default lifetime');

        // WordPress's nonce of a tick (wp-includes/pluggable.php): the
        // formula is checked against wp_create_nonce() for the current tick.
        $tick = (int) wp_nonce_tick($action);
        $user = get_current_user_id();
        $token = wp_get_session_token();
        self::assertNotSame('', $token);
        $of = static fn (int $tick, string $action): string => substr(wp_hash($tick . '|' . $action . '|' . $user . '|' . $token, 'nonce'), -12, 10);
        self::assertSame(wp_create_nonce($action), $of($tick, $action));

        // Made 12 to 24 hours ago: still valid, in its second tick.
        self::assertSame(2, wp_verify_nonce($of($tick - 1, $action), $action));
        self::assertTrue($this->valid(WpSurface::Admin, $of($tick - 1, $action)));
        self::assertTrue($this->valid(WpSurface::Rest, $of($tick - 1, 'wp_rest')));

        // Made 24 hours ago or more: refused.
        self::assertFalse($this->valid(WpSurface::Admin, $of($tick - 2, $action)));
        self::assertFalse($this->valid(WpSurface::Rest, $of($tick - 2, 'wp_rest')));
    }

    /**
     * Logs `$name` in as WordPress does: a new session token in the
     * `logged_in` cookie, and the user current.
     */
    private function logIn(string $name): string
    {
        $id = self::$users[$name];
        $expiration = time() + DAY_IN_SECONDS;
        $token = WP_Session_Tokens::get_instance($id)->create($expiration);
        $_COOKIE[LOGGED_IN_COOKIE] = wp_generate_auth_cookie($id, $expiration, 'logged_in', $token);
        wp_set_current_user($id);
        self::assertSame($token, wp_get_session_token());

        return $token;
    }

    private function verifier(): WpNonceVerifier
    {
        return new WpNonceVerifier(new WpComponentContext('acme', '1.0.0'), new WpAuthenticator(new NullLogger()));
    }

    private function request(WpSurface $surface, ?string $nonce): Request
    {
        $request = Request::create('http://localhost/x', 'POST');
        $request->attributes->set(WpRequestFactory::SURFACE_ATTRIBUTE, $surface->value);

        if ($nonce !== null) {
            $request->headers->set(WpNonceVerifier::NONCE_HEADER, $nonce);
        }

        return $request;
    }

    private function valid(WpSurface $surface, string $nonce): bool
    {
        return $this->verifier()->isRequestValid($this->request($surface, $nonce), 'middag');
    }
}
