<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Cache;

use Closure;
use Middag\Framework\Cache\Conformance\CacheAdapterConformanceTestCase;
use Middag\WordPress\Cache\WpObjectCacheAdapter;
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
final class WpTransientCacheAdapterOnWordPressTest extends CacheAdapterConformanceTestCase
{
    use HoldsTheRowsOfAGroup;

    use LosesTheDatabase;

    private ?bool $external = null;

    protected function setUp(): void
    {
        $this->external = wp_using_ext_object_cache(false);
    }

    protected function tearDown(): void
    {
        $this->letTheRowsGo();
        $this->bringTheDatabaseBack();
        wp_using_ext_object_cache($this->external);
        (new WpObjectCacheAdapter('acme_kit_wp'))->clear();
    }

    protected function createAdapter(): AdapterInterface&CacheItemPoolInterface
    {
        return new WpObjectCacheAdapter('acme_kit_wp');
    }

    /**
     * The server ends the connection, and WordPress finds no server to open another.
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

        $this->loseTheDatabase();

        return $this->bringTheDatabaseBack(...);
    }

    /** Another connection holds the row. */
    protected function refuseToClear(string $key): Closure
    {
        $this->holdTheRowsOf('acme_kit_wp', ':' . $key);

        return $this->letTheRowsGo(...);
    }

    protected function createMisconfigured(): Closure
    {
        return static fn (): WpObjectCacheAdapter => new WpObjectCacheAdapter('');
    }
}
