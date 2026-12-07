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
 * The cache kit (FW-024) on the transient backend: no persistent object
 * cache drop-in, so transients in options, stubbed with expiry as
 * WordPress honours it (WP-012 rule 28); the same kit runs on a real
 * WordPress in tests/Integration/Cache.
 *
 * @internal
 */
#[CoversClass(WpObjectCacheAdapter::class)]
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

    protected function createMisconfigured(): Closure
    {
        return static fn (): WpObjectCacheAdapter => new WpObjectCacheAdapter('');
    }
}
