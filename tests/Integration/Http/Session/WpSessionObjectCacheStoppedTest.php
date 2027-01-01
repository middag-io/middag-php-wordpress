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
use Middag\Framework\Http\Session\HostSession;
use Middag\WordPress\Exception\WordPressAdapterException;
use Middag\WordPress\Tests\Integration\Http\Session\Fixture\ObjectCacheInFiles;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\AbstractLogger;
use Stringable;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * The session of a visitor in a persistent object cache whose server stops and
 * comes back (WP-013). Another process reads what is left.
 *
 * @internal
 */
final class WpSessionObjectCacheStoppedTest extends SessionTestCase
{
    private string $server;

    private ObjectCacheInFiles $cache;

    /** @var list<array{string, mixed}> */
    private array $log = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->server = sys_get_temp_dir() . '/mwp-cache-' . bin2hex(random_bytes(6));
        mkdir($this->server);
        $this->cache = ObjectCacheInFiles::start($this->server);
    }

    protected function tearDown(): void
    {
        ObjectCacheInFiles::end();
        array_map(unlink(...), glob($this->server . '/*') ?: []);
        rmdir($this->server);
        parent::tearDown();
    }

    #[Test]
    public function aVisitorWhoEmptiesTheSessionLosesTheCookie(): void
    {
        $cookies = $this->aVisitor();
        $cookie = $this->change($cookies, static fn (HostSession $session) => $session->clear());

        self::assertTrue($cookie?->isCleared());
        self::assertSame(['The session of a visitor was not deleted.'], $this->messages());
    }

    #[Test]
    public function aChangeThatTheServerTookInAnotherRecordHasANewCookie(): void
    {
        $cookies = $this->aVisitor();
        $cookie = $this->change($cookies, static fn (HostSession $session) => $session->set('note', 'new'), fn (): int => $this->cache->refuses = 1);

        self::assertNotNull($cookie);
        self::assertFalse($cookie->isCleared());
        self::assertSame(['The session of a visitor was not saved.'], $this->messages());
        self::assertSame(['note' => 'new', 'kept' => 'yes'], $this->inAnotherProcess([$this->cookieName() => (string) $cookie->getValue()]));
    }

    #[Test]
    public function aChangeWhileTheServerIsStoppedLosesOnlyTheChange(): void
    {
        $cookies = $this->aVisitor();
        $cookie = $this->change($cookies, static function (HostSession $session): void {
            $session->set('note', 'new');
            $session->remove('kept');
        });

        self::assertNull($cookie, 'the cookie stays');
        self::assertSame(array_fill(0, 2, 'The session of a visitor was not saved.'), $this->messages());
        self::assertSame(['note' => 'old', 'kept' => 'yes'], $this->inAnotherProcess($cookies));
    }

    #[Test]
    public function aServerThatStoppedBeforeTheReadingKeepsTheRecordToo(): void
    {
        $cookies = $this->aVisitor();
        $this->cache->stop();
        $this->visit($cookies);
        $storage = $this->storage(arguments: ['logger' => $this->logger()]);
        $session = $this->session($storage);
        self::assertNull($session->get('note'), 'the server finds nothing');
        $session->set('note', 'new');
        $storage->save();
        $this->cache->comeBack();

        self::assertNull($storage->pendingCookie());
        self::assertSame(['note' => 'old', 'kept' => 'yes'], $this->inAnotherProcess($cookies));
    }

    #[Test]
    public function aRecordThatAnotherRequestDeletedIsNoFailure(): void
    {
        $cookies = $this->aVisitor();
        $this->visit($cookies);
        $storage = $this->storage(arguments: ['logger' => $this->logger()]);
        $session = $this->session($storage);
        self::assertSame('old', $session->get('note'));
        $this->visitInTheMeantime($cookies, $storage->getId());
        $session->clear();
        $storage->save();

        self::assertNull($storage->pendingCookie());
        self::assertSame([], $this->log);
        self::assertSame([], $this->inAnotherProcess($cookies));
    }

    #[Test]
    public function aLoginDeletesTheRecordOfTheVisitorWhenTheServerAnswers(): void
    {
        foreach ([false, true] as $stopped) {
            $this->log = [];
            $cookies = $this->aVisitor();
            $this->visit();
            $browser = $_COOKIE;
            $_COOKIE = $cookies;
            $storage = $this->storage(arguments: ['logger' => $this->logger()]);

            if ($stopped) {
                $this->cache->stop();
            }

            try {
                $storage->endAnonymous();
                $storage->endAnonymous();
            } finally {
                $_COOKIE = $browser;

                if ($stopped) {
                    $this->cache->comeBack();
                }
            }

            self::assertSame($stopped ? ['The session of a visitor was not deleted.'] : [], $this->messages());
            self::assertSame($stopped ? ['note' => 'old', 'kept' => 'yes'] : [], $this->inAnotherProcess($cookies));
        }
    }

    /**
     * @return array<string, string>
     */
    private function aVisitor(): array
    {
        $this->visit();
        $storage = $this->storage();
        $session = $this->session($storage);
        $session->set('note', 'old');
        $session->set('kept', 'yes');
        $storage->save();
        $cookies = [$this->cookieName() => (string) $storage->pendingCookie()?->getValue()];
        self::assertSame(['note' => 'old', 'kept' => 'yes'], $this->inAnotherProcess($cookies), 'the other process sees the same server');

        return $cookies;
    }

    /**
     * One request that reads the session, loses the server and then saves.
     *
     * @param array<string, string>      $cookies
     * @param Closure(HostSession): void $change
     * @param null|Closure(): mixed      $failure what fails; the server stops when null
     */
    private function change(array $cookies, Closure $change, ?Closure $failure = null): ?Cookie
    {
        $this->visit($cookies);
        $storage = $this->storage(arguments: ['logger' => $this->logger()]);
        $session = $this->session($storage);
        self::assertSame('old', $session->get('note'));
        $change($session);
        $failure instanceof Closure ? $failure() : $this->cache->stop();
        $storage->save();

        if (!$failure instanceof Closure) {
            $this->cache->comeBack();
        }

        foreach ($this->log as [, $cause]) {
            self::assertInstanceOf(WordPressAdapterException::class, $cause);
        }

        return $storage->pendingCookie();
    }

    /**
     * @param array<string, string> $cookies
     */
    private function visitInTheMeantime(array $cookies, string $name): void
    {
        self::assertNotSame([], $this->inAnotherProcess($cookies));
        self::assertTrue($this->cache->delete($name, 'transient'));
    }

    /**
     * @param array<string, string> $cookies
     *
     * @return array<string, mixed>
     */
    private function inAnotherProcess(array $cookies): array
    {
        return SessionReadByAnotherProcess::read(self::COMPONENT, $cookies, $this->server);
    }

    /**
     * @return list<string>
     */
    private function messages(): array
    {
        return array_column($this->log, 0);
    }

    private function logger(): AbstractLogger
    {
        $keep = function (string $message, array $context): void {
            $this->log[] = [$message, $context['exception'] ?? null];
        };

        return new class($keep) extends AbstractLogger {
            public function __construct(private readonly Closure $keep) {}

            public function log($level, string|Stringable $message, array $context = []): void
            {
                ($this->keep)((string) $message, $context);
            }
        };
    }
}
