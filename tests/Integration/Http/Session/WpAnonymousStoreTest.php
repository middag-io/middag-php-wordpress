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

/**
 * An anonymous record is a transient keyed by the component and the cookie
 * id (WP-013, "Where the data lives").
 *
 * @internal
 */
#[CoversClass(WpSessionStorage::class)]
final class WpAnonymousStoreTest extends SessionTestCase
{
    #[Test]
    public function theTransientNameHashesTheComponentAndTheId(): void
    {
        $this->visit();
        $storage = $this->storage();
        $this->session($storage)->set('note', 'anonymous');
        $storage->save();
        $cookie = $storage->pendingCookie();
        self::assertNotNull($cookie);
        $id = $this->idOf((string) $cookie->getValue());

        $name = WpSessionStorage::transientName(self::COMPONENT, $id);
        self::assertSame('middaglib_s' . substr(hash('sha256', self::COMPONENT), 0, 8) . '_' . substr(hash('sha256', self::COMPONENT . "\0" . $id), 0, 40), $name);
        self::assertSame($name, $storage->getId());
        self::assertStringNotContainsString($id, $name);
        self::assertSame('anonymous', $this->anonymousRecord($id)['data'][WpSessionStorage::bagKey(self::COMPONENT, 'attributes')]['note'] ?? null);
        self::assertNull($this->anonymousRecord($id, 'session-other'));
    }

    #[Test]
    public function theTtlIsTheIdleLifetime(): void
    {
        foreach ([7200 => [], 600 => ['anonymousIdleTtl' => 600]] as $ttl => $arguments) {
            $this->visit();
            $storage = $this->storage(arguments: $arguments);
            $this->session($storage)->set('note', 'ttl');
            $before = time();
            $storage->save();
            $id = $this->idOf((string) $storage->pendingCookie()?->getValue());

            $timeout = (int) get_option('_transient_timeout_' . WpSessionStorage::transientName(self::COMPONENT, $id));
            self::assertGreaterThanOrEqual($before + $ttl, $timeout);
            self::assertLessThanOrEqual(time() + $ttl, $timeout);
            self::assertSame($timeout, $this->anonymousRecord($id)['exp'] ?? null);
        }
    }

    #[Test]
    public function aMissingTransientStartsAnEmptySessionWithTheSameId(): void
    {
        $this->visit();
        $storage = $this->storage();
        $this->session($storage)->set('note', 'gone soon');
        $storage->save();
        $value = (string) $storage->pendingCookie()?->getValue();
        $id = $this->idOf($value);
        delete_transient(WpSessionStorage::transientName(self::COMPONENT, $id));

        $this->visit([$this->cookieName() => $value]);
        $storage = $this->storage();
        $session = $this->session($storage);
        self::assertNull($session->get('note'));
        $session->set('note', 'again');
        $storage->save();

        self::assertNull($storage->pendingCookie(), 'the browser keeps its cookie: same id');
        self::assertSame(WpSessionStorage::transientName(self::COMPONENT, $id), $storage->getId());
        self::assertSame('again', $this->anonymousRecord($id)['data'][WpSessionStorage::bagKey(self::COMPONENT, 'attributes')]['note'] ?? null);
    }
}
