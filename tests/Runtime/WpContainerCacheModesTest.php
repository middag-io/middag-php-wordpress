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

use Closure;
use Middag\WordPress\Runtime\WpComponentContext;
use Middag\WordPress\Runtime\WpContainerCache;
use Middag\WordPress\Runtime\WpDumpDirectoryProbe;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Tests\Runtime\Fixture\DumpKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Psr\Container\ContainerInterface;
use ReflectionMethod;
use ReflectionParameter;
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
    public function aSymlinkInTheConfiguredPathIsCheckedOnBothSides(): void
    {
        $safe = $this->root . '/safe';
        mkdir($safe, 0o750, true);

        // (a) A link under a temporary directory that points to a safe place:
        // the configured path is under the temporary directory, so it is refused.
        $temporary = $this->root . '/tmp';
        mkdir($temporary, 0o750);
        symlink($safe, $temporary . '/link');
        $probe = new WpDumpDirectoryProbe(temporaryDirectories: static fn (): array => [$temporary]);
        self::assertFalse($this->cache($temporary . '/link/container', $probe)->ensureDirectory());
        self::assertDirectoryDoesNotExist($safe . '/container');

        // The same with the real system temporary directory.
        $systemLink = sys_get_temp_dir() . '/middag-link-' . bin2hex(random_bytes(6));
        symlink($safe, $systemLink);

        try {
            self::assertFalse($this->cache($systemLink . '/container')->ensureDirectory());
            self::assertDirectoryDoesNotExist($safe . '/container');
        } finally {
            @unlink($systemLink);
        }

        // (b) A link inside an ancestor others can write without the sticky
        // bit: another user can swap the link, so it is refused.
        $open = $this->root . '/open';
        mkdir($open, 0o750);
        symlink($safe, $open . '/link');
        chmod($open, 0o777);

        try {
            self::assertFalse($this->cache($open . '/link/container')->ensureDirectory());
            self::assertDirectoryDoesNotExist($safe . '/container');
        } finally {
            chmod($open, 0o750);
        }

        // A link under safe ancestors is followed: the dump lives in the
        // resolved directory and is loaded through it.
        symlink($safe, $this->root . '/linked');
        self::assertTrue($this->cache($this->root . '/linked/container')->ensureDirectory());
        self::assertDirectoryExists($safe . '/container');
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
        $key = substr(basename($this->dumpFiles()[0], '.php'), -16);
        $cache = WpContainerCache::withProbe(new WpComponentContext('dumped', '1.0.0', \dirname(DumpKernel::PLUGIN_FILE)), $this->directory, $key, false, $other);
        self::assertNull($cache->load());

        if (\function_exists('posix_geteuid')) {
            self::assertSame(posix_geteuid(), (new WpDumpDirectoryProbe())->processUser());
            self::assertTrue($this->cache($this->directory)->ensureDirectory(), 'The real process user owns the directory it created.');
        }
    }

    #[Test]
    public function aDirectoryUnderAnAncestorAnotherUserOwnsIsRefused(): void
    {
        mkdir($this->directory, 0o750, true);
        $owner = fileowner($this->root);
        self::assertIsInt($owner);
        $middle = $this->root;

        // The middle ancestor belongs to another user, who could rename the
        // directory away; root and the process user are trusted.
        $foreign = new WpDumpDirectoryProbe(processUser: static fn (): int => $owner, ownerOf: static fn (string $path): int => $path === $middle ? $owner + 1 : $owner);
        $rooted = new WpDumpDirectoryProbe(processUser: static fn (): int => $owner, ownerOf: static fn (string $path): int => $path === $middle ? 0 : $owner);
        $unknown = new WpDumpDirectoryProbe(processUser: static fn (): ?int => null, ownerOf: static fn (string $path): int => $path === $middle ? $owner + 1 : $owner);

        self::assertFalse($this->cache($this->directory, $foreign)->ensureDirectory());
        self::assertTrue($this->cache($this->directory, $rooted)->ensureDirectory());
        self::assertTrue($this->cache($this->directory, $unknown)->ensureDirectory(), 'Without the posix functions the owner is not checked.');

        // A dump already in the directory is not loaded either.
        DumpKernel::init();
        $key = substr(basename($this->dumpFiles()[0], '.php'), -16);
        $cache = WpContainerCache::withProbe(new WpComponentContext('dumped', '1.0.0', \dirname(DumpKernel::PLUGIN_FILE)), $this->directory, $key, false, $foreign);
        self::assertNull($cache->load());
    }

    #[Test]
    public function aParentSegmentInTheConfiguredPathIsRefusedBeforeAnyDirectoryIsCreated(): void
    {
        mkdir($this->root, 0o750, true);

        foreach ([$this->root . '/missing/../made', $this->root . '/missing/..', $this->root . '\missing\..\made'] as $path) {
            self::assertFalse($this->cache($path)->ensureDirectory(), $path);
        }

        self::assertDirectoryDoesNotExist($this->root . '/missing');
        self::assertDirectoryDoesNotExist($this->root . '/made');
        self::assertSame([], glob($this->root . '/*') ?: []);
        // On a POSIX system the backslash form is one name beside the root.
        self::assertFileDoesNotExist($this->root . '\missing\..\made');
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

    #[Test]
    public function aDirectoryWithAModeBitOutside0750IsRefused(): void
    {
        mkdir($this->directory, 0o750, true);

        try {
            self::assertTrue($this->cache($this->directory)->ensureDirectory());

            // Group write, and any access for others, sticky bit or not.
            foreach ([0o770, 0o760, 0o1770, 0o755, 0o751, 0o754] as $mode) {
                chmod($this->directory, $mode);
                clearstatcache();
                self::assertFalse($this->cache($this->directory)->ensureDirectory(), sprintf('%o', $mode));
            }

            chmod($this->directory, 0o700);
            self::assertTrue($this->cache($this->directory)->ensureDirectory(), 'Less than 0750 is accepted.');

            // Only the group-write and other bits are judged: a setgid
            // directory, as a group-shared uploads tree makes them, passes.
            chmod($this->directory, 0o2750);
            clearstatcache();

            if ((fileperms($this->directory) & 0o2000) !== 0) {
                self::assertTrue($this->cache($this->directory)->ensureDirectory(), 'A setgid 02750 directory is accepted.');
            }

            // A product whose directory the group can write compiles in memory.
            chmod($this->directory, 0o770);
            DumpKernel::init();
            self::assertInstanceOf(ContainerBuilder::class, DumpKernel::container());
            self::assertSame([], $this->dumpFiles());
            self::assertSame(1, substr_count($this->log(), 'compiles its container on every request'));
        } finally {
            @chmod($this->directory, 0o750);
        }
    }

    #[Test]
    public function aDumpFileTheGroupOrOthersCanWriteIsNotLoaded(): void
    {
        DumpKernel::init();
        self::assertCount(1, $this->dumpFiles());
        $dump = $this->dumpFiles()[0];

        foreach ([0o660, 0o642] as $mode) {
            WpKernel::resetAll();
            $GLOBALS['__wp_test_actions'] = [];
            chmod($dump, $mode);
            clearstatcache();

            DumpKernel::init();

            // Compiled in memory, with the warning and the notice, and the
            // file is neither included nor written over.
            self::assertInstanceOf(ContainerBuilder::class, DumpKernel::container());
            self::assertSame($mode, fileperms($dump) & 0o777, sprintf('%o', $mode));
            self::assertNotSame([], $GLOBALS['__wp_test_actions']['admin_notices'] ?? []);
        }

        self::assertSame(2, substr_count($this->log(), 'compiles its container on every request'));
    }

    #[Test]
    public function aDumpFileAnotherUserOwnsIsNotLoaded(): void
    {
        [$cache, $component] = $this->freshDump($this->directory);
        $path = (string) $cache->path();
        $owner = fileowner($path);
        self::assertIsInt($owner);
        $key = substr($cache->className(), -16);
        $directory = $this->directory;
        $probed = static fn (?int $user, Closure $ownerOf): WpContainerCache => WpContainerCache::withProbe($component, $directory, $key, false, new WpDumpDirectoryProbe(processUser: static fn (): ?int => $user, ownerOf: $ownerOf));
        $fileOwnedBy = static fn (?int $fileOwner): Closure => static fn (string $file): ?int => str_ends_with($file, '.php') ? $fileOwner : (fileowner($file) === false ? null : fileowner($file));

        $foreign = $probed($owner, $fileOwnedBy($owner + 1));
        self::assertTrue($foreign->refusesDump());
        self::assertNull($foreign->load());
        self::assertTrue($probed($owner, $fileOwnedBy(null))->refusesDump(), 'An owner that cannot be read is refused.');
        self::assertFalse($probed($owner, $fileOwnedBy($owner))->refusesDump());
        self::assertFalse($probed(null, $fileOwnedBy($owner + 1))->refusesDump(), 'Without the posix functions the owner is not checked.');

        // The .meta file ConfigCache unserializes is held to the same rule.
        file_put_contents($path . '.meta', '');
        chmod($path . '.meta', 0o660);
        self::assertTrue($cache->refusesDump());
        self::assertNull($cache->load());
        chmod($path . '.meta', 0o640);
        self::assertFalse($cache->refusesDump());

        self::assertInstanceOf($cache->className(), $cache->load());
    }

    #[Test]
    public function aMetaJsonFileBesideTheDumpIsHeldToTheSameRules(): void
    {
        // ConfigCache writes `<dump>.meta.json` next to `<dump>.meta`: a
        // writable, linked or foreign one refuses the dump like the file.
        [$cache, $component] = $this->freshDump($this->directory);
        $path = (string) $cache->path();
        $json = $path . '.meta.json';
        $owner = fileowner($path);
        self::assertIsInt($owner);

        file_put_contents($json, '{}');
        chmod($json, 0o640);
        self::assertFalse($cache->refusesDump());

        foreach ([0o660, 0o642] as $mode) {
            chmod($json, $mode);
            clearstatcache();
            self::assertTrue($cache->refusesDump(), sprintf('%o', $mode));
            self::assertNull($cache->load());
        }

        chmod($json, 0o640);
        $foreign = WpContainerCache::withProbe($component, $this->directory, substr($cache->className(), -16), false, new WpDumpDirectoryProbe(
            processUser: static fn (): int => $owner,
            ownerOf: static fn (string $file): int => str_ends_with($file, '.meta.json') ? $owner + 1 : $owner,
        ));
        self::assertTrue($foreign->refusesDump(), 'a .meta.json another user owns');

        unlink($json);
        symlink($path . '.meta', $json);
        self::assertTrue($cache->refusesDump(), 'a .meta.json that is a symbolic link, even a dangling one');
        unlink($json);

        self::assertFalse($cache->refusesDump());
        self::assertInstanceOf($cache->className(), $cache->load());
    }

    #[Test]
    public function theDumpIsIncludedThroughTheCheckedPath(): void
    {
        $safe = $this->root . '/safe';
        $evil = $this->root . '/evil';
        $link = $this->root . '/linked';
        mkdir($safe, 0o750, true);
        mkdir($evil . '/container', 0o750, true);
        symlink($safe, $link);
        [$cache, $component] = $this->freshDump($link . '/container');
        self::assertFileExists($safe . '/container/' . $cache->className() . '.php');

        $planted = $evil . '/container/' . $cache->className() . '.php';
        file_put_contents($planted, '<?php return new \Symfony\Component\DependencyInjection\Container();');
        chmod($planted, 0o640);

        // The link is swapped once every check has passed, right before the
        // include: the file the check resolved is the one included.
        $owner = fileowner($safe);
        $swapped = false;
        $swapping = new WpDumpDirectoryProbe(
            processUser: static fn (): ?int => $owner === false ? null : $owner,
            ownerOf: static function (string $file) use ($link, $evil, &$swapped): ?int {
                if (!$swapped && str_ends_with($file, '.php')) {
                    unlink($link);
                    symlink($evil, $link);
                    $swapped = true;
                }

                return fileowner($file) === false ? null : fileowner($file);
            },
        );

        $loaded = WpContainerCache::withProbe($component, $link . '/container', substr($cache->className(), -16), false, $swapping)->load();

        self::assertTrue($swapped);
        self::assertSame($cache->className(), $loaded instanceof ContainerInterface ? $loaded::class : null);
    }

    #[Test]
    public function theWarmPathChecksTheConfiguredPathToo(): void
    {
        $safe = $this->root . '/safe';
        mkdir($safe, 0o750, true);
        [$cache, $component] = $this->freshDump($safe . '/container');
        $key = substr($cache->className(), -16);
        $dump = (string) $cache->path();

        // A link under a temporary directory to the safe directory.
        $temporary = $this->root . '/tmp';
        mkdir($temporary, 0o750);
        symlink($safe, $temporary . '/link');
        $viaTemporary = WpContainerCache::withProbe($component, $temporary . '/link/container', $key, false, new WpDumpDirectoryProbe(temporaryDirectories: static fn (): array => [$temporary]));

        self::assertNull($viaTemporary->load());
        $viaTemporary->clear();
        $viaTemporary->remove();
        self::assertFileExists($dump);

        // A link inside an ancestor others can write without the sticky bit.
        $open = $this->root . '/open';
        mkdir($open, 0o750);
        symlink($safe, $open . '/link');
        chmod($open, 0o777);

        try {
            $viaOpen = new WpContainerCache($component, $open . '/link/container', $key, false);
            self::assertNull($viaOpen->load());
            $viaOpen->clear();
            $viaOpen->remove();
            self::assertFileExists($dump);
        } finally {
            chmod($open, 0o750);
        }

        // A link under safe ancestors is followed on the warm path too.
        symlink($safe, $this->root . '/linked');
        self::assertInstanceOf($cache->className(), (new WpContainerCache($component, $this->root . '/linked/container', $key, false))->load());
    }

    #[Test]
    public function aParentSegmentIsRefusedOnTheWarmPath(): void
    {
        [$cache, $component] = $this->freshDump($this->directory);
        mkdir($this->root . '/sub', 0o750);
        $key = substr($cache->className(), -16);

        foreach ([$this->root . '/sub/../container', $this->root . '/sub/..\container'] as $path) {
            $dotted = new WpContainerCache($component, $path, $key, false);

            self::assertNull($dotted->load(), $path);
            self::assertFalse($dotted->refusesDump(), $path);
            $dotted->clear();
            $dotted->prune();
            $dotted->remove();
        }

        self::assertFileExists((string) $cache->path());
        self::assertFileExists($this->directory . '/index.php');
    }

    #[Test]
    public function theProbeIsNotPartOfTheApiConstructor(): void
    {
        $constructor = new ReflectionMethod(WpContainerCache::class, '__construct');

        self::assertSame(['component', 'directory', 'key', 'debug'], array_map(static fn (ReflectionParameter $parameter): string => $parameter->getName(), $constructor->getParameters()));
        self::assertStringContainsString('@internal', (string) (new ReflectionMethod(WpContainerCache::class, 'withProbe'))->getDocComment());
        self::assertStringContainsString('@internal', (string) (new ReflectionMethod(WpContainerCache::class, 'refusesDump'))->getDocComment());
    }

    /**
     * A dump of a component no other test declares, written through the
     * cache into the directory: its class can be included once.
     *
     * @return array{WpContainerCache, WpComponentContext}
     */
    private function freshDump(string $directory): array
    {
        $component = new WpComponentContext('fresh_' . bin2hex(random_bytes(4)), '1.0.0', \dirname(DumpKernel::PLUGIN_FILE));
        $cache = new WpContainerCache($component, $directory, str_repeat('b', 16), false);
        self::assertTrue($cache->ensureDirectory());
        $cache->write("<?php\nclass " . $cache->className() . " extends \\Symfony\\Component\\DependencyInjection\\Container {}\n", []);

        return [$cache, $component];
    }

    private function cache(string $directory, ?WpDumpDirectoryProbe $probe = null): WpContainerCache
    {
        $component = new WpComponentContext('dumped', '1.0.0', \dirname(DumpKernel::PLUGIN_FILE));

        return $probe instanceof WpDumpDirectoryProbe
            ? WpContainerCache::withProbe($component, $directory, str_repeat('a', 16), false, $probe)
            : new WpContainerCache($component, $directory, str_repeat('a', 16), false);
    }
}
