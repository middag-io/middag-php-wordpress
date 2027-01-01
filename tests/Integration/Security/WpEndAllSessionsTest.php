<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Security;

use Middag\WordPress\Http\Auth\WpAuthenticator;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use WP_Session_Tokens;

/**
 * WP-008, rule 7: one call ends every login of a person, and of nobody else.
 * What is looked at is what WordPress answers to each login cookie.
 *
 * @internal
 */
final class WpEndAllSessionsTest extends TestCase
{
    /** @var array<string, int> */
    private array $users = [];

    protected function setUp(): void
    {
        require_once ABSPATH . 'wp-admin/includes/user.php';

        foreach (['ada', 'bob'] as $name) {
            $id = wp_insert_user(['user_login' => 'end_sessions_' . $name, 'user_pass' => wp_generate_password(), 'user_email' => $name . '@end-sessions.test']);
            self::assertIsInt($id);
            $this->users[$name] = $id;
        }
    }

    protected function tearDown(): void
    {
        unset($_COOKIE[LOGGED_IN_COOKIE]);
        wp_set_current_user(0);
        array_map(wp_delete_user(...), $this->users);
    }

    #[Test]
    public function everyLoginOfThePersonEndsAndNobodyElses(): void
    {
        $cookies = [$this->login('ada'), $this->login('ada')];
        $other = $this->login('bob');

        (new WpAuthenticator(new NullLogger()))->endAllSessions((string) $this->users['ada']);

        self::assertSame([0, 0], array_map($this->userOf(...), $cookies));
        self::assertSame($this->users['bob'], $this->userOf($other));
    }

    #[Test]
    public function theLoginThatAsksStaysOnlyForItsOwnPerson(): void
    {
        $asks = $this->login('ada');
        $elsewhere = $this->login('ada');
        $other = $this->login('bob');
        wp_set_current_user($this->users['ada']);
        $_COOKIE[LOGGED_IN_COOKIE] = $asks;
        $authenticator = new WpAuthenticator(new NullLogger());

        $authenticator->endAllSessions($this->users['ada'], keepCurrent: true);
        self::assertSame($this->users['ada'], $this->userOf($asks));
        self::assertSame(0, $this->userOf($elsewhere));

        $authenticator->endAllSessions($this->users['bob'], keepCurrent: true);
        self::assertSame(0, $this->userOf($other), 'there is no current login of another person to keep');

        $authenticator->endAllSessions($this->users['ada']);
        self::assertSame(0, $this->userOf($asks));
    }

    private function login(string $name): string
    {
        $expires = time() + HOUR_IN_SECONDS;
        $token = WP_Session_Tokens::get_instance($this->users[$name])->create($expires);

        return wp_generate_auth_cookie($this->users[$name], $expires, 'logged_in', $token);
    }

    private function userOf(string $cookie): int
    {
        return (int) wp_validate_auth_cookie($cookie, 'logged_in');
    }
}
