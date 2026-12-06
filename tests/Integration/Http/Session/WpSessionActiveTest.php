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
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpFoundation\Session\SessionBagInterface;
use WP_Session_Tokens;

/**
 * `hostSessionActive()` answers from WordPress, never from the request's
 * attributes (WP-013, "The storage").
 *
 * @internal
 */
#[CoversClass(WpSessionStorage::class)]
final class WpSessionActiveTest extends SessionTestCase
{
    #[Test]
    public function noRequestIsInactive(): void
    {
        $storage = $this->storage();

        self::assertFalse($storage->hostSessionActive());

        $this->visit();
        self::assertTrue($storage->hostSessionActive());

        $this->stack->pop();
        self::assertFalse($storage->hostSessionActive());
    }

    #[Test]
    public function cliIsInactive(): void
    {
        $this->visit();

        self::assertFalse($this->storage(arguments: ['sapi' => 'cli'])->hostSessionActive());
        self::assertFalse($this->storage(arguments: ['sapi' => 'phpdbg'])->hostSessionActive());
        self::assertFalse($this->storage(arguments: ['sapi' => null])->hostSessionActive(), 'the suite itself runs on the CLI');
        self::assertTrue($this->storage(arguments: ['sapi' => 'cli-server'])->hostSessionActive());
    }

    #[Test]
    public function cronIsInactive(): void
    {
        $this->visit();
        $storage = $this->storage();

        add_filter('wp_doing_cron', '__return_true');
        self::assertFalse($storage->hostSessionActive(), 'WP-Cron');
        remove_all_filters('wp_doing_cron');
        self::assertTrue($storage->hostSessionActive());

        $during = null;
        $probe = static function () use ($storage, &$during): void {
            $during = $storage->hostSessionActive();
        };
        add_action('action_scheduler_run_queue', $probe);
        do_action('action_scheduler_run_queue', 'Async Request');
        remove_action('action_scheduler_run_queue', $probe);

        self::assertFalse($during, 'an Action Scheduler run, from WP-Cron or its async request');
        self::assertTrue($storage->hostSessionActive());
    }

    #[Test]
    public function noRequestAttributeDecides(): void
    {
        $request = $this->visit();
        $request->attributes->set('_stateless', true);
        $request->attributes->set('_middaglib_wp_surface', 'rest');
        $request->headers->set('Authorization', 'Bearer forged');
        $request->headers->set('X-WP-Nonce', 'forged');

        self::assertTrue($this->storage()->hostSessionActive(), 'a request the factory did not build is never stateless, whatever it carries');

        $this->signIn('alice');
        $request->attributes->set('_user_id', self::$users['bob']);
        self::assertTrue($this->storage()->hostSessionActive());
    }

    #[Test]
    public function anUnknownTokenIsInactive(): void
    {
        $this->visit();
        $token = $this->signIn('alice');
        $storage = $this->storage();
        self::assertTrue($storage->hostSessionActive());

        WP_Session_Tokens::get_instance(self::$users['alice'])->destroy($token);
        self::assertFalse($storage->hostSessionActive(), 'a token WordPress destroyed');

        $_COOKIE[LOGGED_IN_COOKIE] = wp_generate_auth_cookie(self::$users['alice'], time() + 3600, 'logged_in', 'never-issued-token');
        self::assertFalse($storage->hostSessionActive(), 'a token WordPress never issued');

        $other = $this->signIn('bob');
        wp_set_current_user(self::$users['alice']);
        self::assertFalse($storage->hostSessionActive(), "a token of another user's login");
        self::assertNotSame('', $other);
    }

    #[Test]
    public function aLoggedInUserIsActive(): void
    {
        $this->visit();
        $this->signIn('alice');

        self::assertTrue($this->storage()->hostSessionActive());
    }

    #[Test]
    public function anAnonymousWebVisitorIsActive(): void
    {
        $this->visit();

        self::assertTrue($this->storage()->hostSessionActive());
    }

    #[Test]
    public function startAndGetBagThrowWhileInactive(): void
    {
        $storage = $this->storage();
        $session = $this->session($storage);

        foreach ([static fn (): bool => $storage->start(), static fn (): SessionBagInterface => $storage->getBag('attributes'), static fn () => $session->set('lost', 'write')] as $call) {
            try {
                $call();
                self::fail('A closed host session refuses.');
            } catch (HostSessionInactiveException) {
                self::assertFalse($storage->isStarted());
            }
        }

        // Started, then WordPress ended the login in the same request.
        $this->visit();
        $token = $this->signIn('alice');
        $session->set('before', 'the logout');
        self::assertTrue($storage->isStarted());
        WP_Session_Tokens::get_instance(self::$users['alice'])->destroy($token);

        $this->expectException(HostSessionInactiveException::class);
        $storage->getBag('attributes');
    }
}
