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

use Middag\WordPress\Http\Session\WpSessionStorage;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * `save()` writes at most once, only what changed, and nothing for an empty
 * anonymous session (WP-013, "The storage").
 *
 * @internal
 */
#[CoversClass(WpSessionStorage::class)]
final class WpSessionWriteTest extends SessionTestCase
{
    private int $writes = 0;

    /** The calls that would write, counted before WordPress compares the value. */
    private int $attempts = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->writes = 0;
        add_filter('query', [$this, 'countWrite']);
        add_filter('update_user_metadata', [$this, 'countMetaWrite'], 10, 3);
        add_action('set_transient', [$this, 'countTransientWrite']);
    }

    protected function tearDown(): void
    {
        remove_filter('query', [$this, 'countWrite']);
        remove_filter('update_user_metadata', [$this, 'countMetaWrite']);
        remove_action('set_transient', [$this, 'countTransientWrite']);
        parent::tearDown();
    }

    /**
     * @internal the `query` filter: counts the writes of session records
     */
    public function countWrite(string $sql): string
    {
        if (preg_match('/^\s*(INSERT|UPDATE|DELETE|REPLACE)\b/i', $sql) === 1 && str_contains($sql, 'middaglib')) {
            ++$this->writes;
        }

        return $sql;
    }

    /**
     * @internal the `update_user_metadata` filter: counts every attempt, also one WordPress skips as unchanged
     */
    public function countMetaWrite(mixed $check, int $userId, string $key): mixed
    {
        unset($userId);
        $this->attempts += str_starts_with($key, '_middaglib_session_') ? 1 : 0;

        return $check;
    }

    /**
     * @internal the `set_transient` action: counts every transient the storage sets
     */
    public function countTransientWrite(string $name): void
    {
        $this->attempts += str_starts_with($name, 'middaglib_s') ? 1 : 0;
    }

    #[Test]
    public function anEmptyAnonymousSessionSetsNoCookie(): void
    {
        $this->visit();
        $storage = $this->storage();
        $session = $this->session($storage);
        self::assertNull($session->get('nothing'));
        self::assertSame([], $session->getFlashBag()->all());
        $storage->save();

        self::assertNull($storage->pendingCookie());
        self::assertSame(0, $this->writes);
        self::assertSame([], $this->sent);
    }

    #[Test]
    public function aReadOnlyRequestWritesNothing(): void
    {
        foreach (['alice', null] as $user) {
            $user === null ? $this->signOut() : $this->signIn($user);
            $this->visit();
            $storage = $this->storage();
            $this->session($storage)->set('note', 'kept');
            $storage->save();
            $cookie = $storage->pendingCookie();
            $this->writes = 0;
            $this->attempts = 0;

            $this->visit($cookie instanceof Cookie ? [$this->cookieName() => (string) $cookie->getValue()] : []);
            $reader = $this->storage();
            $session = $this->session($reader);
            self::assertSame('kept', $session->get('note'));
            self::assertSame([], $session->getFlashBag()->peekAll());
            $reader->save();

            self::assertSame(0, $this->writes, ($user ?? 'anonymous') . ': a read is no write');
            self::assertSame(0, $this->attempts, ($user ?? 'anonymous') . ': not even one WordPress would skip');
            self::assertNull($reader->pendingCookie());
        }
    }

    #[Test]
    public function aChangedSessionWritesOnce(): void
    {
        $this->signIn('alice');
        $this->visit();
        $storage = $this->storage();
        $session = $this->session($storage);
        $session->set('a', 1);
        $session->set('b', 2);
        $session->getFlashBag()->add('success', 'x');
        $this->attempts = 0;
        $storage->save();
        $storage->save();

        self::assertSame(1, $this->writes);
        self::assertSame(1, $this->attempts);
    }

    #[Test]
    public function theIdleLifetimeSlidesOnlyBelowHalf(): void
    {
        $this->visit();
        $storage = $this->storage();
        $this->session($storage)->set('note', 'slide');
        $storage->save();
        $value = (string) $storage->pendingCookie()?->getValue();
        $name = WpSessionStorage::transientName(self::COMPONENT, $this->idOf($value));

        foreach ([7200 - 100 => 0, 3600 + 60 => 0, 3600 - 60 => 1, 30 => 1] as $left => $expected) {
            $record = (array) json_decode((string) get_transient($name), true);
            $record['exp'] = time() + $left;
            set_transient($name, (string) json_encode($record), $left);
            $this->writes = 0;

            $this->visit([$this->cookieName() => $value]);
            $reader = $this->storage();
            self::assertSame('slide', $this->session($reader)->get('note'));
            $reader->save();

            self::assertSame($expected, $this->writes === 0 ? 0 : 1, $left . ' seconds left');

            if ($expected === 1) {
                self::assertGreaterThanOrEqual(time() + 7200 - 2, (int) ($this->anonymousRecord($this->idOf($value))['exp'] ?? 0), 'slid to a full idle lifetime');
            }
        }
    }
}
