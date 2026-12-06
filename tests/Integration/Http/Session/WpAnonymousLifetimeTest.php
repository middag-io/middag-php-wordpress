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
 * The absolute lifetime of an anonymous record (WP-013, "Where the data lives").
 *
 * @internal
 */
#[CoversClass(WpSessionStorage::class)]
final class WpAnonymousLifetimeTest extends SessionTestCase
{
    #[Test]
    public function anOldRecordIsDroppedWhateverItsIdleTime(): void
    {
        $this->visit();
        $storage = $this->storage();
        $this->session($storage)->set('note', 'old');
        $storage->save();
        $value = (string) $storage->pendingCookie()?->getValue();
        $name = WpSessionStorage::transientName(self::COMPONENT, $this->idOf($value));

        // Slid many times: idle time left, created more than 12 hours ago.
        $record = (array) json_decode((string) get_transient($name), true);
        $record['created'] = time() - 43200 - 1;
        $record['exp'] = time() + 7000;
        set_transient($name, (string) json_encode($record), 7000);

        $this->visit([$this->cookieName() => $value]);
        $reader = $this->storage();
        $session = $this->session($reader);
        self::assertNull($session->get('note'), 'the old data is gone');
        self::assertFalse(get_transient($name), 'the old record is deleted');

        $session->set('note', 'new');
        $reader->save();
        $issued = $reader->pendingCookie();
        self::assertNotNull($issued, 'the visitor gets a new id');
        self::assertNotSame($this->idOf($value), $this->idOf((string) $issued->getValue()));

        // A younger record under a custom maximum is dropped the same way.
        $this->visit();
        $short = $this->storage(arguments: ['anonymousIdleTtl' => 600, 'anonymousMaxLifetime' => 900]);
        $this->session($short)->set('note', 'short');
        $short->save();
        $shortValue = (string) $short->pendingCookie()?->getValue();
        $shortName = WpSessionStorage::transientName(self::COMPONENT, $this->idOf($shortValue));
        $record = (array) json_decode((string) get_transient($shortName), true);
        self::assertLessThanOrEqual(time() + 600, $record['exp']);
        $record['created'] = time() - 901;
        set_transient($shortName, (string) json_encode($record), 600);

        $this->visit([$this->cookieName() => $shortValue]);
        self::assertNull($this->session($this->storage(arguments: ['anonymousIdleTtl' => 600, 'anonymousMaxLifetime' => 900]))->get('note'));
    }
}
