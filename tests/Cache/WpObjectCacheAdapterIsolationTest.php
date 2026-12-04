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
final class WpObjectCacheAdapterIsolationTest extends WpCacheTestCase
{
    #[Test]
    #[DataProvider('backends')]
    public function groupsAndNamespacesAreIsolated(bool $persistent): void
    {
        $this->useDropIn($persistent);

        $a = new WpObjectCacheAdapter('plugin_a');
        $b = new WpObjectCacheAdapter('plugin_b');
        $a->save($a->getItem('shared')->set('from a'));

        self::assertFalse($b->getItem('shared')->isHit());
        $b->save($b->getItem('shared')->set('from b'));
        self::assertSame('from a', $a->getItem('shared')->get());

        // Same group, two namespaces.
        $one = new WpObjectCacheAdapter('plugin_a', 'one');
        $two = new WpObjectCacheAdapter('plugin_a', 'two');
        $one->save($one->getItem('k')->set(1));

        self::assertFalse($two->getItem('k')->isHit());
        $two->save($two->getItem('k')->set(2));
        self::assertSame(1, $one->getItem('k')->get());

        // Clearing one namespace leaves the other, and the other group, alone.
        $one->clear();
        self::assertFalse($one->getItem('k')->isHit());
        self::assertSame(2, $two->getItem('k')->get());
        self::assertSame('from a', $a->getItem('shared')->get());
        self::assertSame('from b', $b->getItem('shared')->get());
    }
}
