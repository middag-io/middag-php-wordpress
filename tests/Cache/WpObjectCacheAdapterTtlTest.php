<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Cache;

use Middag\WordPress\Cache\WpObjectCacheAdapter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;

/**
 * @internal
 */
#[CoversClass(WpObjectCacheAdapter::class)]
final class WpObjectCacheAdapterTtlTest extends WpCacheTestCase
{
    #[Test]
    public function honoursTtlAndKeepsZeroOutOfAutoload(): void
    {
        // Object cache: the lifetime is the expiry of wp_cache_set(), 0 meaning none.
        $this->useDropIn(true);
        $pool = new WpObjectCacheAdapter('acme', 'ns', 120);

        $pool->save($pool->getItem('default')->set(1));
        $pool->save($pool->getItem('short')->set(2)->expiresAfter(60));

        $unbounded = new WpObjectCacheAdapter('acme', 'other');
        $unbounded->save($unbounded->getItem('forever')->set(3));

        self::assertSame(120, $this->expireOf($pool, 'default', 'ns'));
        self::assertSame(60, $this->expireOf($pool, 'short', 'ns'));
        self::assertSame(0, $this->expireOf($unbounded, 'forever', 'other'));

        // Transients: the same per-item lifetimes.
        $this->useDropIn(false);
        $GLOBALS['__wp_test_object_cache_expire'] = [];
        $pool = new WpObjectCacheAdapter('acme', 'ns', 120);
        $pool->save($pool->getItem('default')->set(1));
        $pool->save($pool->getItem('short')->set(2)->expiresAfter(60));

        self::assertContains(120, $this->transientExpiries());
        self::assertContains(60, $this->transientExpiries());

        // A lifetime of 0 would make set_transient() autoload the row: it gets the no-expiry lifetime.
        $GLOBALS['__wp_test_transient_expiry'] = [];
        $GLOBALS['__wp_test_transients'] = [];
        $forever = new WpObjectCacheAdapter('acme', 'forever');
        $forever->save($forever->getItem('k')->set(1));

        self::assertNotSame([], $this->transientExpiries());
        foreach ($this->transientExpiries() as $expiry) {
            self::assertSame(2592000, $expiry);
        }

        // The no-expiry lifetime is the fourth constructor argument.
        $GLOBALS['__wp_test_transient_expiry'] = [];
        $custom = new WpObjectCacheAdapter('acme', 'custom', 0, 777);
        $custom->save($custom->getItem('k')->set(1));
        foreach ($this->transientExpiries() as $expiry) {
            self::assertSame(777, $expiry);
        }
    }

    private function expireOf(WpObjectCacheAdapter $pool, string $key, string $namespace): int
    {
        foreach ($GLOBALS['__wp_test_object_cache_expire']['acme'] as $id => $expire) {
            if (str_starts_with($id, $namespace . ':') && str_ends_with($id, ':' . $key) || str_ends_with($id, $key) && str_starts_with($id, $namespace)) {
                return $expire;
            }
        }

        self::fail('No entry for ' . $key);
    }

    /**
     * @return list<int>
     */
    private function transientExpiries(): array
    {
        return array_values($GLOBALS['__wp_test_transient_expiry'] ?? []);
    }
}
