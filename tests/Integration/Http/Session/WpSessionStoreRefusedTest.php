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

use Closure;
use Middag\WordPress\Exception\WordPressDatabaseException;
use Middag\WordPress\Http\Session\WpSessionResponseListener;
use Middag\WordPress\Http\Session\WpSessionStorage;
use Middag\WordPress\Tests\Integration\Cache\HoldsTheRowsOfAGroup;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\AbstractLogger;
use Stringable;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use WP_Session_Tokens;

/**
 * A session that the database did not write or delete, because another
 * connection holds its rows: `save()` does not throw, the log has the cause, and
 * an anonymous visitor goes on with another record (WP-013).
 *
 * @internal
 */
final class WpSessionStoreRefusedTest extends SessionTestCase
{
    use HoldsTheRowsOfAGroup;

    /** A row between the two of a record in the index, as the other plugins of a site have. */
    private const string NEIGHBOUR = 'neighbour';

    /** @var list<array{string, string, array<string, mixed>}> */
    private array $log = [];

    protected function setUp(): void
    {
        parent::setUp();
        set_transient(self::NEIGHBOUR, 'x');
    }

    protected function tearDown(): void
    {
        $this->letTheRowsGo();
        delete_transient(self::NEIGHBOUR);
        parent::tearDown();
    }

    #[Test]
    public function aVisitorWhoEmptiesTheSessionFindsItEmptyNext(): void
    {
        $cookies = $this->aVisitorWith(['note' => 'old']);
        $this->visit($cookies);
        $storage = $this->logged();
        $session = $this->session($storage);
        $session->clear();
        $this->holdTheRowsOf($this->group());
        $storage->save();

        $cookie = $storage->pendingCookie();
        self::assertSame($this->cookieName(), $cookie?->getName());
        self::assertTrue($cookie->isCleared(), 'the browser drops the cookie');
        $this->assertLogged('The session of a visitor was not deleted.');

        $this->letTheRowsGo();
        self::assertSame([], $this->inAnotherProcess([]), 'the browser sends no cookie now');
        wp_cache_flush();

        // The same process reads it no more, in this request or in the next one with that cookie.
        self::assertNull($session->get('note'));
        $this->visit($cookies);
        self::assertNull($session->get('note'));
    }

    #[Test]
    public function aVisitorWhoseCookieThisProcessGaveLeavesTheRecordToo(): void
    {
        $this->visit();
        $storage = $this->logged();
        $session = $this->session($storage);
        $session->set('note', 'old');
        $storage->save();

        // The same visitor again, before the browser sent the new cookie.
        $this->visit();
        self::assertSame('old', $session->get('note'));
        $session->clear();
        $this->holdTheRowsOf($this->group());
        $storage->save();
        $this->assertLogged('The session of a visitor was not deleted.');
        $this->letTheRowsGo();
        wp_cache_flush();

        $this->visit();
        self::assertNull($session->get('note'));
    }

    #[Test]
    public function whatAVisitorChangedIsSavedInAnotherRecord(): void
    {
        // Near the end of the names, where few ids come after it.
        do {
            $cookies = $this->aVisitorWith(['note' => 'old', 'kept' => 'yes']);
        } while (!str_contains($this->nameOf($cookies[$this->cookieName()]), '_e'));

        $created = $this->anonymousRecord($this->idOf($cookies[$this->cookieName()]))['created'] ?? null;
        $this->visit($cookies);
        $storage = $this->logged();
        $this->session($storage)->set('note', 'new');
        // Only the rows of this visitor: the others that the search made may come right after.
        $this->holdTheRowsOf($this->group(), substr($this->nameOf($cookies[$this->cookieName()]), -40));
        $storage->save();

        $cookie = $storage->pendingCookie();
        self::assertNotNull($cookie);
        self::assertFalse($cookie->isCleared());
        self::assertNotSame($cookies[$this->cookieName()], $cookie->getValue());
        $this->assertLogged('The session of a visitor was not saved.');
        self::assertGreaterThan($this->nameOf($cookies[$this->cookieName()]), $this->nameOf((string) $cookie->getValue()), 'who holds a row may hold the room before it');
        $this->letTheRowsGo();
        wp_cache_flush();

        self::assertSame(['note' => 'new', 'kept' => 'yes'], $this->inAnotherProcess([$this->cookieName() => (string) $cookie->getValue()]));
        self::assertSame($created, $this->anonymousRecord($this->idOf((string) $cookie->getValue()))['created'] ?? null, 'the absolute lifetime does not start again');

        // The process that changed it follows the new record, also with the cookie of before.
        $this->visit($cookies);
        self::assertSame('new', $this->session($storage)->get('note'));
    }

    #[Test]
    public function theOtherSessionsAreSavedAndEmptiedAsBefore(): void
    {
        $held = $this->aVisitorWith(['note' => 'old']);
        $name = $this->nameOf($held[$this->cookieName()]);
        $writes = $this->aVisitorWith(['note' => 'old']);
        $empties = $this->aVisitorWith(['note' => 'old']);

        // Another plugin has its own record in the same request.
        $this->visit();
        $other = $this->storage('session-other');
        $this->session($other, 'session-other')->set('note', 'old');
        $other->save();
        $ofTheOther = [$this->cookieName('session-other') => (string) $other->pendingCookie()?->getValue()];
        wp_cache_flush();

        $storage = $this->logged();
        $session = $this->session($storage);
        $this->holdTheRowsOf($this->group(), substr($name, -40));
        $this->visit($held + $ofTheOther);
        $session->clear();
        $storage->save();
        self::assertTrue($storage->pendingCookie()?->isCleared());
        $this->assertLogged('The session of a visitor was not deleted.');

        $this->session($other = $this->storage('session-other'), 'session-other')->set('note', 'new');
        $other->save();

        $this->visit($writes);
        $session->set('note', 'new');
        $storage->save();
        self::assertNull($storage->pendingCookie());

        $this->visit($empties);
        $session->clear();
        $storage->save();
        self::assertNull($storage->pendingCookie());

        // A person who logs in, in the same process.
        $this->visit();
        $token = $this->signIn('alice');
        $session->set('note', 'new');
        $storage->save();
        self::assertNotNull($this->loggedInRecord('alice', $token));
        $this->signOut();
        self::assertCount(1, $this->log, 'nothing else was refused');

        // Another process reads what each one saved.
        $this->letTheRowsGo();
        wp_cache_flush();
        $this->visit($writes);
        self::assertSame('new', $this->session($this->storage())->get('note'));
        $this->visit($empties);
        self::assertNull($this->session($this->storage())->get('note'));
        $this->visit($ofTheOther);
        self::assertSame('new', $this->session($this->storage('session-other'), 'session-other')->get('note'));
    }

    #[Test]
    public function withNoRoomForAnotherRecordOnlyTheChangeIsLost(): void
    {
        global $wpdb;

        $cookies = $this->aVisitorWith(['note' => 'old', 'taken' => 'yes']);
        $this->visit($cookies);
        $storage = $this->logged();
        $session = $this->session($storage);
        $session->set('note', 'new');
        $session->remove('taken');
        $this->holdTheTable($wpdb->options);
        $storage->save();

        self::assertNull($storage->pendingCookie(), 'the cookie stays');
        $this->assertLogged('The session of a visitor was not saved.', times: 2);
        $this->letTheRowsGo();
        self::assertSame(['note' => 'old', 'taken' => 'yes'], $this->inAnotherProcess($cookies));
    }

    #[Test]
    public function aNewVisitorGetsNoCookieForARecordThatWasNotSaved(): void
    {
        global $wpdb;

        $this->visit();
        $storage = $this->logged();
        $this->session($storage)->set('note', 'new');
        $this->holdTheTable($wpdb->options);
        $storage->save();

        self::assertNull($storage->pendingCookie());
        $this->assertLogged('The session of a visitor was not saved.');
    }

    #[Test]
    public function onlyTheLifetimeThatWasNotSavedKeepsTheRecord(): void
    {
        $cookies = $this->aVisitorWith(['note' => 'old'], ['anonymousIdleTtl' => 60]);
        $this->visit($cookies);
        // With a longer idle lifetime, less than half of it is left.
        $storage = $this->logged();
        self::assertSame('old', $this->session($storage)->get('note'));
        $this->holdTheRowsOf($this->group());
        $storage->save();

        self::assertNull($storage->pendingCookie());
        $this->assertLogged('The session of a visitor was not saved.');
        $this->letTheRowsGo();
        $this->visit($cookies);
        self::assertSame('old', $this->session($this->storage())->get('note'));
    }

    #[Test]
    public function afterTheHeadersOnlyTheLogSaysIt(): void
    {
        foreach (['clear' => 'The session of a visitor was not deleted.', 'set' => 'The session of a visitor was not saved.'] as $change => $message) {
            $this->log = [];
            $cookies = $this->aVisitorWith(['note' => 'old']);
            $this->visit($cookies);
            $storage = $this->logged();
            $session = $this->session($storage);
            $change === 'clear' ? $session->clear() : $session->set('note', 'new');
            $this->headersSent = true;
            $this->holdTheRowsOf($this->group());
            $storage->save();

            self::assertNull($storage->pendingCookie(), $change);
            $this->assertLogged($message);
            $this->letTheRowsGo();
            $this->headersSent = false;
        }
    }

    #[Test]
    public function aLoggedInPersonHasTheCauseInTheLog(): void
    {
        global $wpdb;

        foreach (['clear' => 'The session of a logged-in person was not deleted.', 'set' => 'The session of a logged-in person was not saved.'] as $change => $message) {
            $this->log = [];
            $this->visit();
            $this->signIn('alice');
            $first = $this->storage();
            $this->session($first)->set('note', 'old');
            $first->save();
            wp_cache_flush();

            $this->visit();
            $storage = $this->logged();
            $session = $this->session($storage);
            self::assertSame('old', $session->get('note'));
            $change === 'clear' ? $session->clear() : $session->set('note', 'new');
            $this->holdTheTable($wpdb->usermeta);
            $storage->save();

            self::assertNull($storage->pendingCookie(), $change);
            $this->assertLogged($message);
            $this->letTheRowsGo();
        }
    }

    #[Test]
    public function aLogoutThatKeptTheRecordIsInTheLog(): void
    {
        global $wpdb;

        $this->visit();
        $token = $this->signIn('alice');
        $storage = $this->logged();
        $this->session($storage)->set('note', 'old');
        $storage->save();
        WP_Session_Tokens::get_instance(self::$users['alice'])->destroy($token);
        $this->holdTheTable($wpdb->usermeta);
        $storage->destroyLoggedIn(self::$users['alice'], $token);
        $this->assertLogged('The session of a logged-in person was not deleted.');
        $this->letTheRowsGo();

        // The row goes now, and then is not there: neither is a failure.
        $this->log = [];
        $storage->destroyLoggedIn(self::$users['alice'], $token);
        $storage->destroyLoggedIn(self::$users['alice'], $token);
        self::assertSame([], $this->log);
        self::assertNull($this->loggedInRecord('alice', $token));
    }

    #[Test]
    public function theCookieLeavesAlsoWhenTheControllerSaved(): void
    {
        $cookies = $this->aVisitorWith(['note' => 'old']);
        $request = $this->visit($cookies);
        $storage = $this->logged();
        $session = $this->session($storage);
        $session->clear();
        $this->holdTheRowsOf($this->group());
        $session->save();

        $event = new ResponseEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST, new Response());
        (new WpSessionResponseListener($storage, $this->stack))->onKernelResponse($event);

        $cookies = $event->getResponse()->headers->getCookies();
        self::assertCount(1, $cookies);
        self::assertTrue($cookies[0]->isCleared());
    }

    /**
     * @param array<string, string> $data
     * @param array<string, mixed>  $arguments
     *
     * @return array<string, string> the cookies of the visitor
     */
    private function aVisitorWith(array $data, array $arguments = []): array
    {
        do {
            $this->visit();
            $storage = $this->storage(arguments: $arguments);
            $session = $this->session($storage);

            foreach ($data as $name => $value) {
                $session->set($name, $value);
            }

            $storage->save();
            $cookie = (string) $storage->pendingCookie()?->getValue();
            // A name at the very end leaves no room after it.
        } while (str_contains($this->nameOf($cookie), '_f'));

        wp_cache_flush();

        return [$this->cookieName() => $cookie];
    }

    private function nameOf(string $cookie): string
    {
        return WpSessionStorage::transientName(self::COMPONENT, $this->idOf($cookie));
    }

    private function group(): string
    {
        return WpSessionStorage::TRANSIENT_PREFIX . WpSessionStorage::componentHash(self::COMPONENT);
    }

    private function logged(): WpSessionStorage
    {
        $keep = function (string $level, string $message, array $context): void {
            $this->log[] = [$level, $message, $context];
        };

        return $this->storage(arguments: ['logger' => new class($keep) extends AbstractLogger {
            public function __construct(private readonly Closure $keep) {}

            public function log($level, string|Stringable $message, array $context = []): void
            {
                ($this->keep)((string) $level, (string) $message, $context);
            }
        }]);
    }

    /**
     * What a new process, with a WordPress of its own, reads with these cookies.
     *
     * @param array<string, string> $cookies
     *
     * @return array<string, mixed>
     */
    private function inAnotherProcess(array $cookies): array
    {
        return SessionReadByAnotherProcess::read(self::COMPONENT, $cookies);
    }

    private function assertLogged(string $message, int $times = 1): void
    {
        self::assertSame(array_fill(0, $times, ['error', $message]), array_map(static fn (array $line): array => [$line[0], $line[1]], $this->log));
        $cause = $this->log[0][2]['exception'] ?? null;
        self::assertInstanceOf(WordPressDatabaseException::class, $cause);
        self::assertStringContainsString('Lock wait timeout', $cause->getMessage());
    }
}
