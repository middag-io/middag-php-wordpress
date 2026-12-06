<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Runtime;

use Middag\WordPress\Runtime\WpComponentContext;
use Middag\WordPress\Runtime\WpContainerCache;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Tests\Runtime\Fixture\DumpKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;

/**
 * WP-011, "Compiled container and its dump", clearing: a cold build prunes
 * the other keys, `deactivate()` clears and `uninstall()` removes.
 *
 * @internal
 */
#[CoversClass(WpContainerCache::class)]
#[CoversClass(WpKernel::class)]
final class WpContainerCacheClearTest extends DumpTestCase
{
    protected function setUp(): void
    {
        require_once __DIR__ . '/../stubs/wp-schema-stubs.php';

        parent::setUp();
    }

    #[Test]
    public function aColdBuildPrunesTheOtherKeys(): void
    {
        mkdir($this->directory, 0o750, true);
        $stale = $this->directory . '/' . $this->cache('dumped', '0123456789abcdef')->className() . '.php';
        file_put_contents($stale, '<?php');
        file_put_contents($stale . '.meta', '');
        $other = $this->directory . '/' . $this->cache('other', '0123456789abcdef')->className() . '.php';
        file_put_contents($other, '<?php');

        $legacy = $this->directory . '/MiddagWpContainer_dumped_0123456789abcdef.php';
        file_put_contents($legacy, '<?php');

        DumpKernel::init();

        self::assertFileDoesNotExist($stale);
        self::assertFileDoesNotExist($stale . '.meta');
        self::assertFileDoesNotExist($legacy, 'a file named before the component tag is pruned too');
        self::assertFileExists($other);
        self::assertCount(1, glob($this->directory . '/MiddagWpContainer_dumped_*.php') ?: []);
    }

    #[Test]
    public function twoProductsInOneDirectoryPruneAndClearOnlyTheirOwnDumps(): void
    {
        // `shop` is a prefix of `shop_pro`, and `shop-pro` and `shop_pro`
        // share one class name part.
        $names = ['shop', 'shop_pro', 'shop-pro'];
        $current = [];
        $stale = [];

        foreach ($names as $name) {
            $current[$name] = $this->cache($name, '1111111111111111');
            self::assertTrue($current[$name]->ensureDirectory());
            $stale[$name] = $this->cache($name, '2222222222222222');

            foreach ([$current[$name], $stale[$name]] as $cache) {
                file_put_contents((string) $cache->path(), '<?php');
                file_put_contents($cache->path() . '.meta', '');
            }
        }

        self::assertCount(3, array_unique(array_map(static fn (WpContainerCache $cache): string => $cache->className(), $current)));

        $current['shop']->prune();

        self::assertFileExists((string) $current['shop']->path());
        self::assertFileExists($current['shop']->path() . '.meta');
        self::assertFileDoesNotExist((string) $stale['shop']->path());
        self::assertFileDoesNotExist($stale['shop']->path() . '.meta');

        foreach (['shop_pro', 'shop-pro'] as $name) {
            self::assertFileExists((string) $current[$name]->path());
            self::assertFileExists((string) $stale[$name]->path());
        }

        $current['shop_pro']->clear();

        self::assertFileDoesNotExist((string) $current['shop_pro']->path());
        self::assertFileDoesNotExist((string) $stale['shop_pro']->path());
        self::assertFileExists((string) $current['shop']->path());
        self::assertFileExists((string) $current['shop-pro']->path());

        // remove() takes this product's dumps; the directory and its deny
        // files stay while another product's dump is in it.
        $current['shop']->remove();

        self::assertFileDoesNotExist((string) $current['shop']->path());
        self::assertFileExists((string) $current['shop-pro']->path());
        self::assertFileExists($this->directory . '/.htaccess');

        $current['shop-pro']->remove();

        self::assertDirectoryDoesNotExist($this->directory);
    }

    #[Test]
    public function deactivateClearsTheDumpAndKeepsTheDenyFiles(): void
    {
        DumpKernel::init();
        DumpKernel::deactivate();

        self::assertSame([], $this->dumpFiles());
        self::assertFileExists($this->directory . '/.htaccess');
        self::assertFileExists($this->directory . '/index.php');
    }

    #[Test]
    public function uninstallKeepsAnotherProductsDump(): void
    {
        DumpKernel::init();
        $other = $this->directory . '/' . $this->cache('other', '0123456789abcdef')->className() . '.php';
        file_put_contents($other, '<?php');

        DumpKernel::uninstall();

        self::assertSame([$other], $this->dumpFiles());
        self::assertFileExists($this->directory . '/index.php');
    }

    #[Test]
    public function uninstallRemovesTheDirectory(): void
    {
        DumpKernel::init();
        DumpKernel::uninstall();

        self::assertDirectoryDoesNotExist($this->directory);
    }

    private function cache(string $component, string $key): WpContainerCache
    {
        return new WpContainerCache(new WpComponentContext($component, '1.0.0'), $this->directory, $key, false);
    }
}
