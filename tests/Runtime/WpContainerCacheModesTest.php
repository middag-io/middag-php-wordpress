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
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * WP-011, "Compiled container and its dump", control d: modes, no symbolic
 * link and no directory writable by others.
 *
 * @internal
 */
#[CoversClass(WpContainerCache::class)]
#[CoversClass(WpKernel::class)]
final class WpContainerCacheModesTest extends DumpTestCase
{
    #[Test]
    public function modesAre0750And0640(): void
    {
        $old = umask(0o000);

        try {
            DumpKernel::init();
        } finally {
            umask($old);
        }

        self::assertSame(0o750, fileperms($this->directory) & 0o777);
        $files = [...$this->dumpFiles(), $this->directory . '/index.php', $this->directory . '/.htaccess', $this->directory . '/web.config'];
        self::assertCount(4, $files);

        foreach ($files as $file) {
            self::assertSame(0o640, fileperms($file) & 0o777, basename($file));
        }
    }

    #[Test]
    public function aSymlinkOrWorldWritableDirectoryIsRefused(): void
    {
        $target = $this->root . '/target';
        mkdir($target, 0o750, true);
        symlink($target, $this->directory);

        self::assertFalse($this->cache($this->directory)->ensureDirectory());
        DumpKernel::init();
        self::assertInstanceOf(ContainerBuilder::class, DumpKernel::container());
        self::assertSame([], glob($target . '/*') ?: []);

        WpKernel::resetAll();
        unlink($this->directory);
        mkdir($this->directory, 0o750);
        chmod($this->directory, 0o757);

        self::assertFalse($this->cache($this->directory)->ensureDirectory());
        DumpKernel::init();
        self::assertInstanceOf(ContainerBuilder::class, DumpKernel::container());
        self::assertSame([], $this->dumpFiles());
    }

    #[Test]
    public function aDumpFileThatIsASymlinkIsNotLoaded(): void
    {
        DumpKernel::init();
        $dump = $this->dumpFiles()[0];
        $elsewhere = $this->root . '/elsewhere.php';
        rename($dump, $elsewhere);
        symlink($elsewhere, $dump);

        WpKernel::resetAll();
        DumpKernel::init();

        self::assertInstanceOf(ContainerBuilder::class, DumpKernel::container());
    }

    private function cache(string $directory): WpContainerCache
    {
        return new WpContainerCache(new WpComponentContext('dumped', '1.0.0', \dirname(DumpKernel::PLUGIN_FILE)), $directory, str_repeat('a', 16), false);
    }
}
