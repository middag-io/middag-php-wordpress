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

use LogicException;
use Middag\WordPress\Http\Auth\WpAuthenticator;
use Middag\WordPress\Http\Session\WpSessionStorage;
use Middag\WordPress\Runtime\WpComponentContext;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use WP_Session_Tokens;

/**
 * The host of the conformance kit: one web request on a stack, a real user
 * and token for the logged-in kit, and the store read back from WordPress.
 */
final class SessionStorageFixture
{
    private static int $user = 0;

    private readonly RequestStack $stack;

    private ?WpSessionStorage $storage = null;

    public function __construct()
    {
        $this->stack = new RequestStack();
        $this->stack->push(Request::create('https://example.org/page'));
    }

    public static function createUsers(string $class): void
    {
        $login = 'session_kit_' . substr(md5($class), 0, 6);
        $id = wp_insert_user(['user_login' => $login, 'user_pass' => wp_generate_password(), 'user_email' => $login . '@session.example.org', 'role' => 'subscriber']);

        if (!\is_int($id)) {
            throw new LogicException('The kit user could not be created.');
        }

        self::$user = $id;
    }

    public static function deleteUsers(): void
    {
        require_once ABSPATH . 'wp-admin/includes/user.php';
        wp_delete_user(self::$user);
        self::$user = 0;
    }

    public function signIn(): void
    {
        $expiration = time() + DAY_IN_SECONDS;
        $token = WP_Session_Tokens::get_instance(self::$user)->create($expiration);
        $_COOKIE[LOGGED_IN_COOKIE] = wp_generate_auth_cookie(self::$user, $expiration, 'logged_in', $token);
        wp_set_current_user(self::$user);
    }

    public function signOut(): void
    {
        unset($_COOKIE[LOGGED_IN_COOKIE]);
        wp_set_current_user(0);
    }

    public function storage(): WpSessionStorage
    {
        return $this->storage = new WpSessionStorage(
            new WpComponentContext('session-kit', '1.0.0'),
            $this->stack,
            new WpAuthenticator(new NullLogger()),
            new NullLogger(),
            sapi: 'fpm-fcgi',
            headersSent: static fn (): bool => false,
            sendHeader: static function (string $line): void {},
        );
    }

    /**
     * The host closes its session: the request is gone from the stack.
     */
    public function close(): void
    {
        $this->stack->pop();
    }

    public function persistedAttribute(string $name): mixed
    {
        $key = $this->storage?->getId() ?? '';

        if ($key === '') {
            return null;
        }

        $raw = get_current_user_id() > 0 ? get_user_meta(get_current_user_id(), $key, true) : get_transient($key);
        $record = \is_string($raw) ? json_decode($raw, true) : null;

        return \is_array($record) ? ($record['data']['_sf2_attributes'][$name] ?? null) : null;
    }
}
