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

use Middag\Framework\Http\Session\HostSessionInactiveException;
use Middag\WordPress\Http\Session\WpSessionStorage;
use Middag\WordPress\Tests\Integration\Http\Session\Fixture\SessionFixtureKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use WP_Application_Passwords;
use WP_User;

/**
 * Stateless entries touch no session (WP-013, "The storage"): cron, Action
 * Scheduler and the CLI in process, an Application Password over real HTTP.
 *
 * @internal
 */
#[CoversClass(WpSessionStorage::class)]
final class WpStatelessEntriesTest extends SessionHttpTestCase
{
    #[Test]
    public function cronAndActionSchedulerTouchNoSession(): void
    {
        $this->visit();
        $storage = $this->storage();

        add_filter('wp_doing_cron', '__return_true');
        $this->assertTouchesNothing($storage);
        remove_all_filters('wp_doing_cron');

        $probe = function () use ($storage): void {
            $this->assertTouchesNothing($storage);
        };
        add_action('action_scheduler_run_queue', $probe);
        do_action('action_scheduler_run_queue', 'WP Cron');
        remove_action('action_scheduler_run_queue', $probe);
    }

    #[Test]
    public function aCliRunTouchesNoSession(): void
    {
        $this->visit();
        $this->signIn('alice');

        $this->assertTouchesNothing($this->storage(arguments: ['sapi' => null]));
    }

    #[Test]
    public function anApplicationPasswordRequestTouchesNoSession(): void
    {
        [$status, $body, $response] = $this->applicationPasswordRequest();

        self::assertSame(200, $status, $body);
        self::assertSame(['hasSession' => false, 'active' => false], json_decode($body, true));
        self::assertSame([], $response['cookies']);
        self::assertSame([], $this->records(), 'no session record was written');
    }

    #[Test]
    public function aStatelessRequestIsInactiveByTheAuthenticator(): void
    {
        // The same user and route with a logged-in cookie and its nonce: the
        // request rides a cookie session, so the host session is open. The
        // capability is granted here too, so the order of the tests does not
        // decide the answer.
        $this->grantTheStateRoute();
        $this->logInJar('alice');
        $_COOKIE[LOGGED_IN_COOKIE] = $this->jar[LOGGED_IN_COOKIE];
        wp_set_current_user(self::$users['alice']);
        $nonce = wp_create_nonce('wp_rest');
        $this->signOut();
        $cookie = $this->http('GET', '/?rest_route=' . rawurlencode('/session-fixture/v1/state'), [], ['X-WP-Nonce: ' . $nonce]);
        self::assertSame(['hasSession' => true, 'active' => true], json_decode($cookie['body'], true));

        // The Application Password request: WordPress validated a non-cookie
        // credential, the authenticator calls it stateless, the storage closes.
        $this->jar = [];
        [, $body] = $this->applicationPasswordRequest();
        self::assertFalse(json_decode($body, true)['active'] ?? null);
    }

    /**
     * @return array{0: int, 1: string, 2: array{status: int, headers: array<string, list<string>>, cookies: array<string, string>, body: string}}
     */
    private function applicationPasswordRequest(): array
    {
        $user = $this->grantTheStateRoute();
        $created = WP_Application_Passwords::create_new_application_password($user->ID, ['name' => 'session-suite-' . bin2hex(random_bytes(3))]);
        self::assertIsArray($created);

        $response = $this->http('GET', '/?rest_route=' . rawurlencode('/session-fixture/v1/state'), [], ['Authorization: Basic ' . base64_encode($user->user_login . ':' . $created[0])]);

        return [$response['status'], $response['body'], $response];
    }

    private function grantTheStateRoute(): WP_User
    {
        $user = get_user_by('id', self::$users['alice']);
        self::assertInstanceOf(WP_User::class, $user);
        $user->add_cap(SessionFixtureKernel::capability());

        return $user;
    }

    /**
     * @return list<string>
     */
    private function records(): array
    {
        global $wpdb;

        return array_map(strval(...), $wpdb->get_col("SELECT meta_key FROM {$wpdb->usermeta} WHERE meta_key LIKE '\\_middaglib\\_session\\_%'"));
    }

    private function assertTouchesNothing(WpSessionStorage $storage): void
    {
        self::assertFalse($storage->hostSessionActive());

        try {
            $this->session($storage)->set('lost', 'write');
            self::fail('A stateless entry has no session.');
        } catch (HostSessionInactiveException) {
            self::assertFalse($storage->isStarted());
        }
    }
}
