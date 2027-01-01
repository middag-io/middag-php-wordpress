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

/**
 * Clears the globals the cache stubs keep, for a test that cannot extend
 * {@see WpCacheTestCase}.
 *
 * @internal
 */
trait ResetsCacheGlobals
{
    private function resetCacheGlobals(): void
    {
        foreach (['__wp_test_transients', '__wp_test_transient_expiry', '__wp_test_transient_deadline', '__wp_test_transient_delete_refused', '__wp_test_installing', '__wp_test_object_cache', '__wp_test_object_cache_expire', '__wp_test_object_cache_deadline', '__wp_test_object_cache_off', '__wp_test_ext_object_cache', '__wp_test_ext_object_cache_calls', '__wp_test_cache_flushes', 'wpdb'] as $name) {
            unset($GLOBALS[$name]);
        }
    }
}
