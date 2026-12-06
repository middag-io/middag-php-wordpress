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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * @internal
 */
#[CoversClass(WpObjectCacheAdapter::class)]
final class WpObjectCacheAdapterKeysTest extends WpCacheTestCase
{
    #[Test]
    #[DataProvider('backends')]
    public function hashesLongIdsAndStoresFalse(bool $persistent): void
    {
        $this->useDropIn($persistent);
        $pool = new WpObjectCacheAdapter('acme', 'ns');

        // An id over the backend limit is hashed, and still round-trips.
        $long = str_repeat('k', 400);
        $pool->save($pool->getItem($long)->set('long'));
        self::assertSame('long', $pool->getItem($long)->get());

        $names = $persistent
            ? array_keys($GLOBALS['__wp_test_object_cache']['acme'])
            : array_keys($GLOBALS['__wp_test_transients']);
        $limit = $persistent ? 250 : 172;
        self::assertNotEmpty($names);
        foreach ($names as $name) {
            self::assertLessThanOrEqual($limit, strlen($name), $name);
        }

        // Two long ids with the same head do not collide.
        $other = str_repeat('k', 399) . 'x';
        $pool->save($pool->getItem($other)->set('other'));
        self::assertSame('long', $pool->getItem($long)->get());
        self::assertSame('other', $pool->getItem($other)->get());

        // A stored false is a hit, not a miss.
        $pool->save($pool->getItem('flag')->set(false));
        $item = $pool->getItem('flag');
        self::assertTrue($item->isHit());
        self::assertFalse($item->get());
        self::assertTrue($pool->hasItem('flag'));

        // A key that was never stored is a miss.
        self::assertFalse($pool->getItem('absent')->isHit());
        self::assertFalse($pool->hasItem('absent'));
    }

    #[Test]
    public function aLongGroupShortensTheObjectCacheIdLimit(): void
    {
        // A Memcached drop-in builds '<WP_CACHE_KEY_SALT><blog id>:<group>:<id>'
        // and refuses a key over 250 bytes: with a 52-byte salt and the
        // largest blog id, every stored id still fits.
        $this->useDropIn(true);
        $group = str_repeat('g', 40);
        $pool = new WpObjectCacheAdapter($group, 'ns');

        // Ids of every length up to and over the bare 250-byte limit.
        foreach ([100, 150, 200, 231, 241, 300] as $length) {
            $pool->save($pool->getItem(str_repeat('k', $length))->set($length));
            self::assertSame($length, $pool->getItem(str_repeat('k', $length))->get());
        }

        $ids = array_keys($GLOBALS['__wp_test_object_cache'][$group]);
        self::assertNotEmpty($ids);

        foreach ($ids as $id) {
            self::assertLessThanOrEqual(250, \strlen(str_repeat('s', 52) . '4294967295:' . $group . ':' . $id), $id);
        }
    }

    #[Test]
    public function aLongGroupShortensTheTransientIdLimit(): void
    {
        $this->useDropIn(false);
        $group = str_repeat('g', 40);
        $pool = new WpObjectCacheAdapter($group, 'ns');

        $pool->save($pool->getItem(str_repeat('k', 300))->set(1));

        foreach (array_keys($GLOBALS['__wp_test_transients']) as $name) {
            self::assertLessThanOrEqual(172, strlen($name));
        }
    }
}
