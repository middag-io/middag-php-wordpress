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

use PHPUnit\Framework\TestCase;

/**
 * Resets the globals the WordPress cache stubs read, and picks the backend.
 *
 * @internal
 */
abstract class WpCacheTestCase extends TestCase
{
    private const array GLOBALS = [
        '__wp_test_transients',
        '__wp_test_transient_expiry',
        '__wp_test_object_cache',
        '__wp_test_object_cache_expire',
        '__wp_test_ext_object_cache',
        '__wp_test_ext_object_cache_calls',
        '__wp_test_cache_flushes',
        'wpdb',
    ];

    protected function setUp(): void
    {
        $this->resetGlobals();
    }

    protected function tearDown(): void
    {
        $this->resetGlobals();
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function backends(): iterable
    {
        yield 'object cache drop-in' => [true];

        yield 'transients' => [false];
    }

    protected function useDropIn(bool $persistent): void
    {
        $GLOBALS['__wp_test_ext_object_cache'] = $persistent;
    }

    private function resetGlobals(): void
    {
        foreach (self::GLOBALS as $name) {
            unset($GLOBALS[$name]);
        }
    }
}
