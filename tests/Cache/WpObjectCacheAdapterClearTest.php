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
use wpdb;

/**
 * @internal
 */
#[CoversClass(WpObjectCacheAdapter::class)]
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
    public function theTransientBackendListsTheClearedRowsWithOnePreparedQueryAndDeletesEachThroughWordPress(): void
    {
        require_once __DIR__ . '/../stubs/wp-schema-stubs.php';

        $this->useDropIn(false);
        $GLOBALS['wpdb'] = $wpdb = new class extends wpdb {
            public string $options = 'wp_options';
        };

        $pool = new WpObjectCacheAdapter('acme', 'ns');
        $pool->save($pool->getItem('a')->set(1));

        $rows = [
            '_transient_acme_ns:v1:a',
            '_transient_timeout_acme_ns:v1:a',
            '_transient_acme_:ns:',
            '_transient_timeout_acme_:ns:',
        ];
        $wpdb->mock_col = $rows;
        $saved = $GLOBALS['__wp_test_options'] ?? null;
        $GLOBALS['__wp_test_options'] = array_fill_keys($rows, 'x');

        try {
            self::assertTrue($pool->clear());

            $prepares = array_values(array_filter($wpdb->calls, static fn (array $c): bool => $c['method'] === 'prepare'));
            self::assertCount(1, $prepares);
            self::assertSame(
                'SELECT option_name FROM wp_options WHERE option_name LIKE %s OR option_name LIKE %s',
                $prepares[0]['args'][0],
            );
            // Both the value row and the timeout row of the cleared namespace, with the prefix escaped for LIKE.
            self::assertStringStartsWith('\_transient\_acme\_ns:', $prepares[0]['args'][1]);
            self::assertStringStartsWith('\_transient\_timeout\_acme\_ns:', $prepares[0]['args'][2]);

            // No raw DELETE: each row goes through delete_option(), which keeps the options cache in step.
            self::assertSame([], array_values(array_filter($wpdb->calls, static fn (array $c): bool => $c['method'] === 'query')));
            self::assertCount(1, array_filter($wpdb->calls, static fn (array $c): bool => $c['method'] === 'get_col'));

            // The namespace-version rows are never collected.
            self::assertSame(['_transient_acme_:ns:', '_transient_timeout_acme_:ns:'], array_keys($GLOBALS['__wp_test_options']));
        } finally {
            if ($saved === null) {
                unset($GLOBALS['__wp_test_options']);
            } else {
                $GLOBALS['__wp_test_options'] = $saved;
            }
        }
    }

    #[Test]
    public function theObjectCacheBackendRunsNoQueryOnClear(): void
    {
        $this->useDropIn(true);
        $GLOBALS['wpdb'] = $wpdb = new class extends wpdb {
            public string $options = 'wp_options';
        };

        $pool = new WpObjectCacheAdapter('acme');
        $pool->save($pool->getItem('a')->set(1));

        self::assertTrue($pool->clear());
        self::assertSame([], $wpdb->calls);
    }
}
