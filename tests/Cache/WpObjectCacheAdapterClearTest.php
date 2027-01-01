<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Cache;

use Middag\WordPress\Cache\WpObjectCacheAdapter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use wpdb;

/**
 * @internal
 */
final class WpObjectCacheAdapterClearTest extends WpCacheTestCase
{
    #[Test]
    #[DataProvider('backends')]
    public function clearsByVersionAndNeverFlushesGroup(bool $persistent): void
    {
        $this->useDropIn($persistent);
        $GLOBALS['wpdb'] = new class extends wpdb {
            public string $options = 'wp_options';
        };

        $pool = new WpObjectCacheAdapter('acme', 'ns');
        $pool->save($pool->getItem('a')->set(1));
        $pool->save($pool->getItem('b')->set(2));
        self::assertTrue($pool->getItem('a')->isHit());

        // A second pool of the same namespace sees the clear too once it re-reads the stored version
        // (Symfony keeps the version in memory until reset(), as on every request start).
        $other = new WpObjectCacheAdapter('acme', 'ns');
        self::assertTrue($other->getItem('b')->isHit());

        self::assertTrue($pool->clear());

        self::assertFalse($pool->getItem('a')->isHit());
        self::assertFalse($pool->getItem('b')->isHit());
        $other->reset();
        self::assertFalse($other->getItem('b')->isHit());
        self::assertFalse($pool->hasItem('a'));

        // New writes land under the new version.
        $pool->save($pool->getItem('a')->set(3));
        self::assertSame(3, $pool->getItem('a')->get());

        // No group or global flush, ever.
        self::assertSame([], $GLOBALS['__wp_test_cache_flushes'] ?? []);
    }

    #[Test]
    #[DataProvider('backends')]
    public function noBackendRunsAQueryOnClear(bool $persistent): void
    {
        $this->useDropIn($persistent);
        $GLOBALS['wpdb'] = $wpdb = new class extends wpdb {
            public string $options = 'wp_options';
        };

        $pool = new WpObjectCacheAdapter('acme');
        $pool->save($pool->getItem('a')->set(1));

        self::assertTrue($pool->clear());
        self::assertSame([], $wpdb->calls);
    }
}
