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
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Config\Resource\FileResource;

/**
 * WP-011, "Compiled container and its dump", writing and freshness: the
 * write is atomic, debug on refreshes on a source change, debug off trusts
 * the dump.
 *
 * @internal
 */
#[CoversClass(WpContainerCache::class)]
final class ContainerDumpFreshnessTest extends DumpTestCase
{
    #[Test]
    public function theWriteIsAtomic(): void
    {
        $cache = $this->cache(str_repeat('1', 16), false);
        self::assertTrue($cache->ensureDirectory());
        $cache->write($this->code($cache->className()), []);
        $path = (string) $cache->path();

        $reader = fopen($path, 'r');
        self::assertIsResource($reader);
        $inode = fileinode($path);

        $cache->write($this->code($cache->className(), 'second'), []);

        // The new content arrived by rename: a new inode, while an open reader
        // still reads the complete first file.
        clearstatcache();
        self::assertNotSame($inode, fileinode($path));
        self::assertStringContainsString("'first'", (string) stream_get_contents($reader));
        fclose($reader);
        self::assertStringContainsString("'second'", (string) file_get_contents($path));
        self::assertSame([], glob($this->directory . '/*.tmp*') ?: []);
        self::assertCount(4, array_diff(scandir($this->directory) ?: [], ['.', '..']));
    }

    #[Test]
    public function debugOnRefreshesOnASourceChange(): void
    {
        $source = $this->root . '/Source.php';
        mkdir($this->root, 0o750, true);
        file_put_contents($source, '<?php');
        touch($source, time() - 100);

        $cache = $this->cache(str_repeat('2', 16), true);
        self::assertTrue($cache->ensureDirectory());
        $cache->write($this->code($cache->className()), [new FileResource($source)]);

        self::assertNotNull($cache->load());

        touch($source, time() + 100);
        // Symfony memoizes a check per resource and dump time in the process:
        // a new dump time stands for the next request.
        touch((string) $cache->path(), time() - 50);
        clearstatcache();

        self::assertNull($this->cache(str_repeat('2', 16), true)->load());
    }

    #[Test]
    public function debugOffTrustsTheDump(): void
    {
        $source = $this->root . '/Source.php';
        mkdir($this->root, 0o750, true);
        file_put_contents($source, '<?php');

        $cache = $this->cache(str_repeat('3', 16), false);
        self::assertTrue($cache->ensureDirectory());
        $cache->write($this->code($cache->className()), [new FileResource($source)]);

        touch($source, time() + 100);
        clearstatcache();

        self::assertFileDoesNotExist($cache->path() . '.meta');
        self::assertNotNull($this->cache(str_repeat('3', 16), false)->load());
    }

    private function cache(string $key, bool $debug): WpContainerCache
    {
        return new WpContainerCache(new WpComponentContext('fresh', '1.0.0', '/srv/www/plugins/fresh'), $this->directory, $key, $debug);
    }

    private function code(string $class, string $marker = 'first'): string
    {
        return sprintf("<?php\n\nclass %s extends \\Symfony\\Component\\DependencyInjection\\Container\n{\n    public const MARKER = %s;\n}\n", $class, var_export($marker, true));
    }
}
