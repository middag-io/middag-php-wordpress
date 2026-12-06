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
use Middag\WordPress\Runtime\WpDumpDirectoryProbe;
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

    #[Test]
    public function deactivateAndUninstallLeaveARefusedDirectoryAlone(): void
    {
        DumpKernel::init();
        $dumps = $this->dumpFiles();
        self::assertCount(1, $dumps);
        chmod($this->directory, 0o770);

        try {
            DumpKernel::deactivate();
            self::assertSame($dumps, $this->dumpFiles());

            DumpKernel::uninstall();
            self::assertSame($dumps, $this->dumpFiles());
            self::assertFileExists($this->directory . '/index.php');
        } finally {
            chmod($this->directory, 0o750);
        }

        // A directory another user owns: clear() and remove() touch nothing.
        $owner = fileowner($this->directory);
        self::assertIsInt($owner);
        $foreign = WpContainerCache::withProbe(new WpComponentContext('dumped', '1.0.0'), $this->directory, str_repeat('0', 16), false, new WpDumpDirectoryProbe(processUser: static fn (): int => $owner + 1));
        $foreign->clear();
        $foreign->remove();
        self::assertSame($dumps, $this->dumpFiles());

        // A configured path that is a symbolic link to the directory.
        $link = $this->root . '/link';
        symlink($this->directory, $link);
        DumpKernel::$directory = $link;
        DumpKernel::deactivate();
        DumpKernel::uninstall();
        self::assertSame($dumps, $this->dumpFiles());
    }

    #[Test]
    public function aProductNamedAfterAnotherProductsTagPrunesNothingOfIt(): void
    {
        // `shop_<tag of shop>` would read `shop`'s current names as its own
        // names before the tag.
        $shop = $this->cache('shop', '1111111111111111');
        self::assertTrue($shop->ensureDirectory());
        file_put_contents((string) $shop->path(), '<?php');
        file_put_contents($shop->path() . '.meta', '');

        $impostor = $this->cache('shop_' . substr(hash('sha256', 'shop'), 0, 8), '2222222222222222');
        self::assertStringStartsWith('MiddagWpContainer_shop_' . substr(hash('sha256', 'shop'), 0, 8) . '_', $shop->className());

        $impostor->prune();
        $impostor->clear();
        $impostor->remove();

        self::assertFileExists((string) $shop->path());
        self::assertFileExists($shop->path() . '.meta');
    }

    #[Test]
    public function onlyTheColdBuildPrunesAFileOfTheNameBeforeTheTag(): void
    {
        // `shop-pro` and `shop_pro` share the class-name part `shop_pro`: a
        // file of the old name cannot tell which one wrote it.
        $dash = $this->cache('shop-pro', '1111111111111111');
        $underscore = $this->cache('shop_pro', '1111111111111111');
        self::assertTrue($dash->ensureDirectory());
        $legacy = $this->directory . '/MiddagWpContainer_shop_pro_0123456789abcdef.php';
        file_put_contents($legacy, '<?php');
        file_put_contents($legacy . '.meta', '');

        // clear() (deactivate) and remove() (uninstall) leave it, and it
        // keeps the directory like another product's dump.
        $dash->clear();
        $underscore->clear();
        $dash->remove();
        self::assertFileExists($legacy);
        self::assertFileExists($legacy . '.meta');
        self::assertFileExists($this->directory . '/index.php');

        // The cold build's prune() takes it, the part matched whole.
        $this->cache('shop', '1111111111111111')->prune();
        self::assertFileExists($legacy);

        $underscore->prune();
        self::assertFileDoesNotExist($legacy);
        self::assertFileDoesNotExist($legacy . '.meta');
    }

    #[Test]
    public function aDirectoryNamedLikeAGlobPatternTouchesNoNeighbourDump(): void
    {
        // As a glob pattern, `site[1]` matches `site1`: the dumps of the
        // neighbour would be pruned, cleared and removed outside the checked
        // directory.
        $patterned = new WpContainerCache(new WpComponentContext('shop', '1.0.0'), $this->root . '/site[1]', '1111111111111111', false);
        $neighbour = new WpContainerCache(new WpComponentContext('shop', '1.0.0'), $this->root . '/site1', '2222222222222222', false);
        self::assertTrue($patterned->ensureDirectory());
        self::assertTrue($neighbour->ensureDirectory());

        file_put_contents((string) $patterned->path(), '<?php');
        file_put_contents((string) $neighbour->path(), '<?php');
        file_put_contents($neighbour->path() . '.meta', '');

        $patterned->prune();
        self::assertFileExists((string) $patterned->path());
        self::assertFileExists((string) $neighbour->path(), 'prune() keeps the neighbour dump');

        $patterned->clear();
        self::assertFileDoesNotExist((string) $patterned->path());
        self::assertFileExists((string) $neighbour->path(), 'clear() keeps the neighbour dump');
        self::assertFileExists($neighbour->path() . '.meta');

        $patterned->remove();
        self::assertDirectoryDoesNotExist($this->root . '/site[1]', 'no neighbour dump holds the directory back');
        self::assertFileExists((string) $neighbour->path(), 'remove() keeps the neighbour dump');
        self::assertFileExists($neighbour->path() . '.meta');
    }

    private function cache(string $component, string $key): WpContainerCache
    {
        return new WpContainerCache(new WpComponentContext($component, '1.0.0'), $this->directory, $key, false);
    }
}
