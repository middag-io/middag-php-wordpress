<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Cache;

use Closure;
use Middag\Framework\Cache\Conformance\CacheAdapterConformanceTestCase;
use Middag\WordPress\Cache\WpObjectCacheAdapter;
use PHPUnit\Framework\Attributes\CoversClass;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Cache\Adapter\AdapterInterface;

/**
 * The cache kit (FW-024) on a real WordPress without a persistent object
 * cache: the adapter writes transients, which WordPress keeps in options and
 * expires itself (WP-012 rule 28). The object cache backend needs a
 * persistent drop-in, which core WordPress does not ship (its in-memory
 * cache ignores expiry); it runs on the stubs in tests/Cache.
 *
 * @internal
 */
#[CoversClass(WpObjectCacheAdapter::class)]
final class WpTransientCacheAdapterOnWordPressTest extends CacheAdapterConformanceTestCase
{
    private ?bool $external = null;

    protected function setUp(): void
    {
        $this->external = wp_using_ext_object_cache(false);
    }

    protected function tearDown(): void
    {
        wp_using_ext_object_cache($this->external);
        (new WpObjectCacheAdapter('acme_kit_wp'))->clear();
    }

    protected function createAdapter(): AdapterInterface&CacheItemPoolInterface
    {
        return new WpObjectCacheAdapter('acme_kit_wp');
    }

    protected function createMisconfigured(): Closure
    {
        return static fn (): WpObjectCacheAdapter => new WpObjectCacheAdapter('');
    }
}
