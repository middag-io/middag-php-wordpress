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
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * WP-011, "Compiled container and its dump", control d: modes, no symbolic
 * link, no directory writable by others or under an ancestor others can write
 * without the sticky bit, and no directory another user owns.
 *
 * @internal
 */
#[CoversClass(WpContainerCache::class)]
#[CoversClass(WpDumpDirectoryProbe::class)]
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
    public function aDirectoryUnderAnAncestorOthersCanWriteIsRefusedUnlessSticky(): void
    {
        $open = $this->root . '/open';
        mkdir($open, 0o750, true);
        chmod($open, 0o777);
        $directory = $open . '/container';

        try {
            self::assertFalse($this->cache($directory)->ensureDirectory());
            self::assertDirectoryDoesNotExist($directory);

            DumpKernel::$directory = $directory;
            DumpKernel::init();
            self::assertInstanceOf(ContainerBuilder::class, DumpKernel::container());
            self::assertDirectoryDoesNotExist($directory);

            // With the sticky bit nobody else can rename the directory away.
            chmod($open, 0o1777);
            self::assertTrue($this->cache($directory)->ensureDirectory());

            // A directory others can write is refused, sticky bit or not.
            chmod($directory, 0o1777);
            self::assertFalse($this->cache($directory)->ensureDirectory());
        } finally {
            @chmod($directory, 0o750);
            @chmod($open, 0o750);
        }
    }

    #[Test]
    public function aDirectoryOwnedByAnotherUserIsRefused(): void
    {
        mkdir($this->directory, 0o750, true);
        $owner = fileowner($this->directory);
        self::assertIsInt($owner);

        $self = new WpDumpDirectoryProbe(processUser: static fn (): int => $owner);
        $other = new WpDumpDirectoryProbe(processUser: static fn (): int => $owner + 1);
        $unknown = new WpDumpDirectoryProbe(processUser: static fn (): ?int => null);

        self::assertTrue($this->cache($this->directory, $self)->ensureDirectory());
        self::assertFalse($this->cache($this->directory, $other)->ensureDirectory());
        self::assertTrue($this->cache($this->directory, $unknown)->ensureDirectory(), 'Without the posix functions the owner is not checked.');
        self::assertFalse($this->cache($this->directory, new WpDumpDirectoryProbe(processUser: static fn (): int => $owner, ownerOf: static fn (string $path): ?int => null))->ensureDirectory(), 'An owner that cannot be read is refused.');

        // A dump already in the directory is not loaded once the owner differs.
        DumpKernel::init();
        self::assertCount(1, $this->dumpFiles());
        $key = substr(basename($this->dumpFiles()[0], '.php'), \strlen('MiddagWpContainer_dumped_'));
        $cache = new WpContainerCache(new WpComponentContext('dumped', '1.0.0', \dirname(DumpKernel::PLUGIN_FILE)), $this->directory, $key, false, $other);
        self::assertNull($cache->load());

        if (\function_exists('posix_geteuid')) {
            self::assertSame(posix_geteuid(), (new WpDumpDirectoryProbe())->processUser());
            self::assertTrue($this->cache($this->directory)->ensureDirectory(), 'The real process user owns the directory it created.');
        }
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

    private function cache(string $directory, ?WpDumpDirectoryProbe $probe = null): WpContainerCache
    {
        return new WpContainerCache(new WpComponentContext('dumped', '1.0.0', \dirname(DumpKernel::PLUGIN_FILE)), $directory, str_repeat('a', 16), false, $probe);
    }
}
