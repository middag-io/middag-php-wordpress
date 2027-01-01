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

/**
 * The cache kit (FW-024) on the object cache backend: a persistent object
 * cache drop-in (`wp_using_ext_object_cache()` true), stubbed with expiry as
 * a drop-in honours it (WP-012 rule 28).
 *
 * @internal
 */
final class WpObjectCacheAdapterConformanceTest extends CacheAdapterConformanceTestCase
{
    use ResetsCacheGlobals;

    protected function setUp(): void
    {
        $this->resetCacheGlobals();
        $GLOBALS['__wp_test_ext_object_cache'] = true;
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
     * The server behind the drop-in goes off, and comes back with what it had.
     *
     * The clause about the pause is not run. It saves an entry before the server goes
     * off, and after an answer in the request a reading that finds nothing does not ask
     * whether the server is there (WP-012, 2026-12-29). So the pause begins later.
     */
    protected function breakBackend(): ?Closure
    {
        if ($this->name() === 'aBackendThatFailedIsNotAskedForAWhile') {
            return null;
        }

        $GLOBALS['__wp_test_object_cache_off'] = true;

        return static function (): void {
            $GLOBALS['__wp_test_object_cache_off'] = false;
        };
    }

    protected function createMisconfigured(): Closure
    {
        return static fn (): WpObjectCacheAdapter => new WpObjectCacheAdapter('');
    }
}
