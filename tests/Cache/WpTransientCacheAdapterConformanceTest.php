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

use Closure;
use Middag\Framework\Cache\Conformance\CacheAdapterConformanceTestCase;
use Middag\WordPress\Cache\WpObjectCacheAdapter;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Cache\Adapter\AdapterInterface;
use wpdb;

/**
 * The cache kit (FW-024) on the transient backend: no persistent object
 * cache drop-in, so transients in options, stubbed with expiry as
 * WordPress honours it (WP-012 rule 28); the same kit runs on a real
 * WordPress in tests/Integration/Cache.
 *
 * @internal
 */
final class WpTransientCacheAdapterConformanceTest extends CacheAdapterConformanceTestCase
{
    use ResetsCacheGlobals;

    protected function setUp(): void
    {
        $this->resetCacheGlobals();
        $GLOBALS['__wp_test_ext_object_cache'] = false;
    }

    protected function tearDown(): void
    {
        $this->resetCacheGlobals();
    }

    protected function createAdapter(): AdapterInterface&CacheItemPoolInterface
    {
        return new WpObjectCacheAdapter('acme_kit');
    }

    /**
     * The database keeps the row that it is asked to delete.
     *
     * The clause about the pause is not run. It asks for a reading that fails, and
     * `get_transient()` gives one answer to that and to a value that is not there. To
     * tell them apart, each of those readings would need one more statement (WP-012).
     */
    protected function breakBackend(): ?Closure
    {
        if ($this->name() === 'aBackendThatFailedIsNotAskedForAWhile') {
            return null;
        }

        $GLOBALS['wpdb'] = new wpdb();
        $GLOBALS['__wp_test_transient_delete_refused'] = true;

        return static function (): void {
            $GLOBALS['__wp_test_transient_delete_refused'] = false;
        };
    }

    protected function createMisconfigured(): Closure
    {
        return static fn (): WpObjectCacheAdapter => new WpObjectCacheAdapter('');
    }
}
