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

use Middag\Framework\Http\Session\FlashShareListener;
use Middag\Framework\Http\Session\RequestSessionListener;
use Middag\WordPress\Http\Session\WpSessionStorage;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * `getName()` names the cookie that identifies the session of this request,
 * so `hasPreviousSession()` is true exactly when a session may exist
 * (WP-013, "The storage").
 *
 * @internal
 */
#[CoversClass(WpSessionStorage::class)]
final class WpSessionNameTest extends SessionTestCase
{
    #[Test]
    public function aLoggedInUserUsesTheLoggedInCookieName(): void
    {
        $this->visit();
        $this->signIn('alice');

        self::assertSame(LOGGED_IN_COOKIE, $this->storage()->getName());
    }

    #[Test]
    public function anAnonymousVisitorUsesTheAnonymousCookieName(): void
    {
        $this->visit();

        self::assertSame($this->cookieName(), $this->storage()->getName());
        self::assertSame($this->cookieName('session-other'), $this->storage('session-other')->getName());
        self::assertNotSame($this->cookieName(), $this->cookieName('session-other'));
    }

    #[Test]
    public function hasPreviousSessionIsTrueForBoth(): void
    {
        $storage = $this->storage();
        $session = $this->session($storage);

        $anonymous = $this->visit([$this->cookieName() => 'any-value']);
        $anonymous->setSession($session);
        self::assertTrue($anonymous->hasPreviousSession());

        $this->signIn('alice');
        $loggedIn = $this->visit([LOGGED_IN_COOKIE => (string) $_COOKIE[LOGGED_IN_COOKIE]]);
        $loggedIn->setSession($session);
        self::assertTrue($loggedIn->hasPreviousSession());
    }

    #[Test]
    public function aRequestWithNeitherStartsNoSession(): void
    {
        $reads = 0;
        $count = static function (mixed $value) use (&$reads): mixed {
            ++$reads;

            return $value;
        };
        $queries = static function (string $sql) use (&$reads): string {
            $reads += str_contains($sql, 'middaglib') ? 1 : 0;

            return $sql;
        };
        add_filter('query', $queries);
        add_filter('get_user_metadata', $count);

        $storage = $this->storage();
        $session = $this->session($storage);
        $request = $this->visit();
        $event = new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST);

        (new RequestSessionListener($session, $storage))($event);
        (new FlashShareListener(hostSession: $storage))($event);

        remove_filter('query', $queries);
        remove_filter('get_user_metadata', $count);
        self::assertTrue($request->hasSession());
        self::assertFalse($request->hasPreviousSession());
        self::assertFalse($storage->isStarted(), 'no cookie, no session started');
        self::assertSame(0, $reads, 'nothing was read from a store');
    }
}
