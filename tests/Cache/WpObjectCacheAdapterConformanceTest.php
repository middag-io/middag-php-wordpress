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

use Closure;
use Middag\Framework\Cache\Conformance\CacheAdapterConformanceTestCase;
use Middag\WordPress\Cache\WpObjectCacheAdapter;
use PHPUnit\Framework\Attributes\CoversClass;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Cache\Adapter\AdapterInterface;

/**
 * The cache kit (FW-024) on the object cache backend: a persistent object
 * cache drop-in (`wp_using_ext_object_cache()` true), stubbed with expiry as
 * a drop-in honours it (WP-012 rule 28).
 *
 * @internal
 */
#[CoversClass(WpObjectCacheAdapter::class)]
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

    protected function createMisconfigured(): Closure
    {
        return static fn (): WpObjectCacheAdapter => new WpObjectCacheAdapter('');
    }
}
