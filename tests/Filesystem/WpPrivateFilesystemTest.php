<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Filesystem;

use Closure;
use Middag\Framework\Exception\MiddagConflictException;
use Middag\Framework\Exception\MiddagInfrastructureException;
use Middag\Framework\Filesystem\ContentsChangedException;
use Middag\Framework\Filesystem\Contract\OpenFileInterface;
use Middag\Framework\Filesystem\DigestMismatchException;
use Middag\Framework\Filesystem\UnsafeStoreException;
use Middag\WordPress\Filesystem\WpPrivateFilesystem;
use Middag\WordPress\Runtime\WpDumpDirectoryProbe;
use Middag\WordPress\Runtime\WpPluginOptions;
use Middag\WordPress\Runtime\WpPrivateDirectory;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Test;
use ReflectionClassConstant;

/**
 * The protected store (WP-006 row 8): the controls b and d of the container
 * dump (WP-011) applied to the plugin's files.
 *
 * @internal
 */
final class WpPrivateFilesystemTest extends PrivateStoreTestCase
{
    #[Test]
    public function denyFilesAndModesAreWritten(): void
    {
        $store = new WpPrivateFilesystem('acme', $this->root . '/store');

        $store->write('reports/2026/summary.txt', 'secret');

        $directory = $this->root . '/store';
        self::assertSame("<?php\n", file_get_contents($directory . '/index.php'));
        self::assertStringContainsString('Require all denied', (string) file_get_contents($directory . '/.htaccess'));
        self::assertStringContainsString('Deny from all', (string) file_get_contents($directory . '/.htaccess'));
        self::assertStringContainsString('<add accessType="Deny" users="*" />', (string) file_get_contents($directory . '/web.config'));

        clearstatcache();
        self::assertSame(0o750, fileperms($directory) & 0o777);
        self::assertSame(0o750, fileperms($directory . '/reports') & 0o777);
        self::assertSame(0o750, fileperms($directory . '/reports/2026') & 0o777);
        self::assertSame(0o640, fileperms($directory . '/reports/2026/summary.txt') & 0o777);

        foreach (WpPrivateDirectory::DENY_FILES as $name) {
            self::assertSame(0o640, fileperms($directory . '/' . $name) & 0o777, $name);
        }

        self::assertSame('secret', $store->read('reports/2026/summary.txt'));
        self::assertSame([], glob($directory . '/reports/2026/.wp-store-*') ?: [], 'No temporary file is left.');
    }

    #[Test]
    public function theTemporaryFileOfAWriteHasAnInertExtension(): void
    {
        // The temporary file sits in the served directory while the write
        // runs: a name without an extension could be sent without a type.
        $store = new WpPrivateFilesystem('acme', $this->root . '/store');
        $name = Closure::bind(fn (string $directory): string => $this->temporaryPath($directory), $store, WpPrivateFilesystem::class);
        self::assertInstanceOf(Closure::class, $name);

        $first = $name($this->root . '/store');
        $second = $name($this->root . '/store');

        self::assertSame($this->root . '/store', \dirname($first));
        self::assertMatchesRegularExpression('~/\.wp-store-[a-f0-9]{16}\.bin\z~', $first);
        self::assertContains('bin', (new ReflectionClassConstant(WpPrivateFilesystem::class, 'STORED_EXTENSIONS'))->getValue());
        self::assertNotSame($first, $second);
    }

    #[Test]
    public function aTakenPathIsRefusedAndTheFileThatWasThereStays(): void
    {
        $store = new WpPrivateFilesystem('acme', $this->root . '/store');
        $store->write('invoice.pdf', 'first');

        try {
            $store->write('invoice.pdf', 'second');
            self::fail('A taken path was written over.');
        } catch (MiddagConflictException $conflict) {
            self::assertSame(409, $conflict->getStatusCode());
            self::assertStringNotContainsString('invoice', $conflict->getMessage());
        }

        self::assertSame('first', $store->read('invoice.pdf'));
        $store->write('invoice.pdf', 'third', replace: true);
        self::assertSame('third', $store->read('invoice.pdf'));
        self::assertSame([], glob($this->root . '/store/.wp-store-*') ?: [], 'No temporary file is left.');
        clearstatcache();
        self::assertSame(0o640, fileperms($this->root . '/store/invoice.pdf') & 0o777);
        self::assertSame(1, stat($this->root . '/store/invoice.pdf')['nlink'] ?? 0);
    }

    #[Test]
    public function aNameThatAnotherRequestTookMeanwhileIsNotLost(): void
    {
        // The other request takes the name between the look and the step.
        $probe = new WpDumpDirectoryProbe(temporaryDirectories: static fn (): array => [], hardLink: static function (string $from, string $to): bool {
            file_put_contents($to, 'of the other request');

            return @link($from, $to);
        });
        $store = WpPrivateFilesystem::withProbe('acme', $this->root . '/store', null, $probe);

        try {
            $store->write('invoice.pdf', 'mine');
            self::fail('The file of the other request was lost.');
        } catch (MiddagConflictException) {
            self::assertSame('of the other request', file_get_contents($this->root . '/store/invoice.pdf'));
        }
    }

    #[Test]
    public function aDiskWithNoHardLinkRefusesTheWriteUntilTheRiskIsAccepted(): void
    {
        $probe = new WpDumpDirectoryProbe(temporaryDirectories: static fn (): array => [], hardLink: static fn (): bool => false);
        $store = WpPrivateFilesystem::withProbe('acme', $this->root . '/store', null, $probe);

        try {
            $store->write('invoice.pdf', 'first');
            self::fail('The write was not refused.');
        } catch (UnsafeStoreException $unsafe) {
            self::assertSame(UnsafeStoreException::NOT_IN_ONE_STEP, $unsafe->getErrorCode());
        }

        self::assertFalse($store->exists('invoice.pdf'));
        $store->write('invoice.pdf', 'asked to replace', replace: true);
        self::assertSame('asked to replace', $store->read('invoice.pdf'));

        $accepting = WpPrivateFilesystem::withProbe('acme', $this->root . '/store', null, $probe, acceptNotInOneStep: true);
        $accepting->write('other.pdf', 'first');
        self::assertSame('first', $accepting->read('other.pdf'));
        $this->expectException(MiddagConflictException::class);
        $accepting->write('other.pdf', 'second');
    }

    #[Test]
    public function aNameThatTheDiskDoesNotTakeIsNotCalledUnsafe(): void
    {
        $store = new WpPrivateFilesystem('acme', $this->root . '/store');

        try {
            $store->write(str_repeat('a', 300) . '.txt', 'x');
            self::fail('A name longer than the disk takes was accepted.');
        } catch (MiddagInfrastructureException $failure) {
            self::assertNotInstanceOf(UnsafeStoreException::class, $failure);
        }
    }

    #[Test]
    public function otherContentsThanTheOnesThatTheSenderSaidAreNotWritten(): void
    {
        $store = new WpPrivateFilesystem('acme', $this->root . '/sent');
        $store->write('a.txt', 'first', sha256: hash('sha256', 'first'));

        try {
            $store->write('a.txt', 'cut', replace: true, sha256: hash('sha256', 'the whole'));
            self::fail('The write was not refused.');
        } catch (DigestMismatchException) {
            self::assertSame('first', $store->read('a.txt'));
        }
    }

    #[Test]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function aWriteIsComparedWithWhatWasGivenUnlessTurnedOff(): void
    {
        // A disk that gives back something else.
        eval('namespace Middag\WordPress\Filesystem; function hash_file(): string { return "other"; }');

        $other = new WpPrivateFilesystem('acme', $this->root . '/other');

        try {
            $other->write('a.txt', 'given');
            self::fail('The write was not refused.');
        } catch (ContentsChangedException $changed) {
            self::assertSame('contents_changed', $changed->getErrorCode());
        }

        self::assertFalse($other->exists('a.txt'));
        self::assertSame([], glob($this->root . '/other/.wp-store-*'), 'no temporary file stays');

        (new WpPrivateFilesystem('acme', $this->root . '/other', compareAfterWrite: false))->write('b.txt', 'given');
        self::assertTrue($other->exists('b.txt'), 'turned off');

        // The write that goes straight into the file is compared too.
        (new WpPrivateFilesystem('acme', $this->root . '/other', compareAfterWrite: false))->write('box/b.txt', 'given');
        chmod($this->root . '/other/box', 0o550);

        if (is_writable($this->root . '/other/box')) {
            return;
        }

        try {
            (new WpPrivateFilesystem('acme', $this->root . '/other', acceptNotWhole: true))->write('box/b.txt', 'again', replace: true);
            self::fail('The write was not refused.');
        } catch (ContentsChangedException) {
            self::assertSame('again', file_get_contents($this->root . '/other/box/b.txt'));
        } finally {
            chmod($this->root . '/other/box', 0o750);
        }
    }

    #[Test]
    public function aFolderThatAcceptsNoNewFileIsWrittenInPlaceOnlyWhenThePluginAcceptsTheRisk(): void
    {
        $store = new WpPrivateFilesystem('acme', $this->root . '/closed');
        $accepting = new WpPrivateFilesystem('acme', $this->root . '/closed', acceptNotWhole: true);
        $store->write('box/a.txt', 'first');
        chmod($this->root . '/closed/box', 0o550);

        if (is_writable($this->root . '/closed/box')) {
            self::markTestSkipped('This user writes in any folder.');
        }

        try {
            foreach ([[$store, 'box/a.txt', true, UnsafeStoreException::class], [$accepting, 'box/a.txt', false, MiddagConflictException::class], [$accepting, 'box/new.txt', true, MiddagInfrastructureException::class]] as [$files, $path, $replace, $refusal]) {
                try {
                    $files->write($path, 'second', $replace);
                    self::fail('The write was not refused.');
                } catch (MiddagConflictException|MiddagInfrastructureException $refused) {
                    self::assertInstanceOf($refusal, $refused);
                }

                self::assertSame('first', $store->read('box/a.txt'));
            }

            // A file that another user could have written is not written into.
            chmod($this->root . '/closed/box/a.txt', 0o660);

            try {
                $accepting->write('box/a.txt', 'second', replace: true);
                self::fail('The write was not refused.');
            } catch (MiddagInfrastructureException) {
                self::assertSame('first', file_get_contents($this->root . '/closed/box/a.txt'));
            }

            chmod($this->root . '/closed/box/a.txt', 0o640);
            $accepting->write('box/a.txt', 'second', replace: true);
            self::assertSame('second', $store->read('box/a.txt'));
        } finally {
            chmod($this->root . '/closed/box', 0o750);
        }
    }

    #[Test]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function whatAProcessThatDiedLeftGoesAwayAfterADay(): void
    {
        // Every write looks, and not one in a hundred.
        eval('namespace Middag\WordPress\Filesystem; function random_int(): int { return 1; }');

        $store = new WpPrivateFilesystem('acme', $this->root . '/store');
        $store->write('kept.txt', 'x');
        $old = $this->root . '/store/.wp-store-0123456789abcdef.bin';
        $new = $this->root . '/store/.wp-store-fedcba9876543210.bin';
        $other = $this->root . '/store/.wp-store-mine.bin';
        array_map(touch(...), [$old, $new, $other, $this->root . '/store/kept.txt'], [time() - 90_000, time() - 3_600, time() - 90_000, time() - 90_000]);

        $store->write('a.txt', 'x');

        self::assertFileDoesNotExist($old);
        self::assertFileExists($new);
        self::assertFileExists($other);
        self::assertTrue($store->exists('kept.txt'));
    }

    #[Test]
    public function aComparedWriteOfAGoodDiskGoesThrough(): void
    {
        $comparing = new WpPrivateFilesystem('acme', $this->root . '/store', compareAfterWrite: true);
        $comparing->write('good.txt', 'given');
        self::assertSame('given', $comparing->read('good.txt'));
    }

    #[Test]
    public function aFolderThatTakesNoNewFileKeepsWhatIsThere(): void
    {
        if (\function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('root writes anywhere.');
        }

        $store = new WpPrivateFilesystem('acme', $this->root . '/store');
        $store->write('sub/a.txt', 'first');
        chmod($this->root . '/store/sub', 0o550);

        try {
            $store->write('sub/a.txt', 'second', replace: true);
            self::fail('The write was not refused.');
        } catch (UnsafeStoreException $unsafe) {
            self::assertSame(UnsafeStoreException::NOT_WHOLE, $unsafe->getErrorCode());
        } finally {
            chmod($this->root . '/store/sub', 0o750);
        }

        self::assertSame('first', $store->read('sub/a.txt'));
    }

    #[Test]
    public function aFileIsOpenedUnderTheSameRulesAsARead(): void
    {
        $store = new WpPrivateFilesystem('acme', $this->root . '/store');
        $store->write('large.bin', '0123456789');
        symlink($this->root . '/store/large.bin', $this->root . '/store/link.bin');

        $file = $store->open('large.bin');
        self::assertSame(10, $file->size());
        self::assertSame('0123456789', implode('', iterator_to_array($file->pieces(), false)));
        $file->close();

        $this->assertRefused(static fn (): OpenFileInterface => $store->open('link.bin'));
        $this->assertRefused(static fn (): OpenFileInterface => $store->open('missing.bin'));
    }

    #[Test]
    public function anExistingDenyFileIsKept(): void
    {
        mkdir($this->root . '/store', 0o750);
        file_put_contents($this->root . '/store/.htaccess', "# site rule\nRequire all denied\n");

        (new WpPrivateFilesystem('acme', $this->root . '/store'))->write('a.txt', 'x');

        self::assertSame("# site rule\nRequire all denied\n", file_get_contents($this->root . '/store/.htaccess'));
        self::assertFileExists($this->root . '/store/web.config');
    }

    #[Test]
    public function aSymlinkIsRefused(): void
    {
        $outside = $this->root . '/outside';
        mkdir($outside, 0o750);
        file_put_contents($outside . '/target.txt', 'outside');

        // The store directory itself is a link.
        symlink($outside, $this->root . '/linked-store');
        $this->assertRefused(fn () => (new WpPrivateFilesystem('acme', $this->root . '/linked-store'))->write('a.txt', 'x'));
        self::assertFileDoesNotExist($outside . '/a.txt');

        $store = new WpPrivateFilesystem('acme', $this->root . '/store');
        $store->write('real.txt', 'real');

        // A file of the store is a link to a file outside it.
        symlink($outside . '/target.txt', $this->root . '/store/link.txt');
        $this->assertRefused(static fn (): string => $store->read('link.txt'));
        $this->assertRefused(static fn () => $store->write('link.txt', 'overwritten'));
        $this->assertRefused(static fn () => $store->delete('link.txt'));
        self::assertFalse($store->exists('link.txt'));
        self::assertSame('outside', file_get_contents($outside . '/target.txt'));
        self::assertTrue(is_link($this->root . '/store/link.txt'));

        // A directory of the store is a link to a directory outside it.
        symlink($outside, $this->root . '/store/sub');
        $this->assertRefused(static fn () => $store->write('sub/new.txt', 'x'));
        $this->assertRefused(static fn (): string => $store->read('sub/target.txt'));
        $this->assertRefused(static fn () => $store->delete('sub/target.txt'));
        self::assertFileDoesNotExist($outside . '/new.txt');
        self::assertFileExists($outside . '/target.txt');

        // A deny file replaced by a link refuses the whole store.
        unlink($this->root . '/store/web.config');
        symlink($outside . '/target.txt', $this->root . '/store/web.config');
        $this->assertRefused(static fn () => $store->write('other.txt', 'x'));
    }

    #[Test]
    public function aDirectoryOpenToOthersOrWritableByTheGroupIsRefused(): void
    {
        foreach ([0o755, 0o770, 0o757] as $mode) {
            $directory = $this->root . '/store-' . decoct($mode);
            mkdir($directory);
            chmod($directory, $mode);

            $this->assertRefused(static fn () => (new WpPrivateFilesystem('acme', $directory))->write('a.txt', 'x'), decoct($mode));
            self::assertFileDoesNotExist($directory . '/a.txt');
        }

        $store = new WpPrivateFilesystem('acme', $this->root . '/store');
        $store->write('sub/a.txt', 'x');
        chmod($this->root . '/store/sub', 0o755);
        $this->assertRefused(static fn (): string => $store->read('sub/a.txt'), 'sub-directory 0755');

        chmod($this->root . '/store/sub', 0o750);
        chmod($this->root . '/store/sub/a.txt', 0o666);
        $this->assertRefused(static fn (): string => $store->read('sub/a.txt'), 'file 0666');
    }

    #[Test]
    public function aDirectoryOrFileOfAnotherUserIsRefused(): void
    {
        $store = $this->root . '/store';
        $probe = new WpDumpDirectoryProbe(static fn (): int => 1000, static fn (string $path): int => $path === realpath($store) ? 2000 : 1000, static fn (): array => []);

        $this->assertRefused(static fn () => WpPrivateFilesystem::withProbe('acme', $store, null, $probe)->write('a.txt', 'x'));

        (new WpPrivateFilesystem('acme', $store))->write('a.txt', 'x');
        $file = (string) realpath($store . '/a.txt');
        $fileProbe = new WpDumpDirectoryProbe(static fn (): int => 1000, static fn (string $path): int => $path === $file ? 2000 : 1000, static fn (): array => []);

        $this->assertRefused(static fn (): string => WpPrivateFilesystem::withProbe('acme', $store, null, $fileProbe)->read('a.txt'));
    }

    #[Test]
    public function neverInThePluginOrATemporaryDirectory(): void
    {
        $plugin = $this->root . '/plugins/acme';
        mkdir($plugin, 0o750, true);

        $this->assertRefused(static fn () => (new WpPrivateFilesystem('acme', $plugin . '/store', $plugin))->write('a.txt', 'x'), 'plugin directory');
        self::assertDirectoryDoesNotExist($plugin . '/store');

        $temporary = $this->root . '/tmp';
        mkdir($temporary, 0o750);
        $probe = new WpDumpDirectoryProbe(null, null, static fn (): array => [$temporary]);
        $this->assertRefused(static fn () => WpPrivateFilesystem::withProbe('acme', $temporary . '/store', null, $probe)->write('a.txt', 'x'), 'temporary directory');
        self::assertDirectoryDoesNotExist($temporary . '/store');

        $this->assertRefused(fn () => (new WpPrivateFilesystem('acme', $this->root . '/a/../store'))->write('a.txt', 'x'), 'a .. segment');
        self::assertDirectoryDoesNotExist($this->root . '/a');
    }

    #[Test]
    public function theDefaultIsUnderUploadsAndTheOptionOverridesIt(): void
    {
        $uploads = $this->root . '/uploads';
        mkdir($uploads, 0o750);
        $GLOBALS['__wp_test_upload_dir'] = ['basedir' => $uploads, 'baseurl' => 'http://example.test/wp-content/uploads', 'error' => false];

        $default = WpPrivateFilesystem::defaultDirectory('acme');
        $segment = $GLOBALS['__wp_test_options'][WpPrivateFilesystem::SEGMENT_OPTION] ?? null;
        self::assertIsString($segment);
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/D', $segment);
        self::assertSame($uploads . '/middaglib-private/acme-' . $segment, $default);
        self::assertFalse($GLOBALS['__wp_test_option_autoload'][WpPrivateFilesystem::SEGMENT_OPTION], 'The segment option is autoloaded.');

        (new WpPrivateFilesystem('acme'))->write('a.txt', 'default');
        self::assertSame('default', file_get_contents($uploads . '/middaglib-private/acme-' . $segment . '/a.txt'));
        // The area lists no store: it holds the deny files too.
        self::assertSame("<?php\n", file_get_contents($uploads . '/middaglib-private/index.php'));
        self::assertStringContainsString('Require all denied', (string) file_get_contents($uploads . '/middaglib-private/.htaccess'));

        $override = $this->root . '/elsewhere';
        $options = new WpPluginOptions('/srv/plugins/acme/acme.php', 'acme', 'acme_', privateDirectory: $override);
        (new WpPrivateFilesystem('acme', $options->privateDirectory))->write('a.txt', 'override');
        self::assertSame('override', file_get_contents($override . '/a.txt'));

        $GLOBALS['__wp_test_upload_dir'] = ['basedir' => '', 'error' => 'no uploads'];
        self::assertNull(WpPrivateFilesystem::defaultDirectory('acme'));
        $this->assertRefused(static fn () => (new WpPrivateFilesystem('acme'))->write('a.txt', 'x'), 'no uploads directory');
    }

    #[Test]
    public function theDefaultSegmentIsStoredOnceAndDiffersBetweenSites(): void
    {
        $uploads = $this->root . '/uploads';
        mkdir($uploads, 0o750);
        $GLOBALS['__wp_test_upload_dir'] = ['basedir' => $uploads, 'baseurl' => 'http://example.test/wp-content/uploads', 'error' => false];

        $first = WpPrivateFilesystem::defaultDirectory('acme');
        self::assertSame($first, WpPrivateFilesystem::defaultDirectory('acme'), 'The segment changed between two calls.');
        self::assertNotNull($first);
        self::assertStringEndsWith('-' . $GLOBALS['__wp_test_options'][WpPrivateFilesystem::SEGMENT_OPTION], (string) WpPrivateFilesystem::defaultDirectory('billing'), 'One segment per site.');

        // Another site (no stored segment) draws its own.
        unset($GLOBALS['__wp_test_options'][WpPrivateFilesystem::SEGMENT_OPTION]);
        self::assertNotSame($first, WpPrivateFilesystem::defaultDirectory('acme'));

        // A stored value of another shape is never used as a path segment.
        $GLOBALS['__wp_test_options'][WpPrivateFilesystem::SEGMENT_OPTION] = '../../public';
        self::assertNull(WpPrivateFilesystem::defaultDirectory('acme'));
        $this->assertRefused(static fn () => (new WpPrivateFilesystem('acme'))->write('a.txt', 'x'), 'malformed segment');
        self::assertDirectoryDoesNotExist($this->root . '/public');
    }

    #[Test]
    public function aPathThatCouldLiftTheDenyFilesIsRefused(): void
    {
        $store = new WpPrivateFilesystem('acme', $this->root . '/store');
        $store->write('sub/kept.txt', 'kept');

        foreach (['.htaccess', 'sub/.htaccess', '.user.ini', 'sub/.hidden/a.txt', 'web.config', 'sub/WEB.CONFIG', 'index.php', 'sub/Index.php', '../a.txt', 'a/../../b.txt', "a\0.txt", '', '/'] as $path) {
            $this->assertRefused(static fn () => $store->write($path, 'Require all granted'), $path);
        }

        self::assertStringContainsString('Require all denied', (string) file_get_contents($this->root . '/store/.htaccess'));
        self::assertFileDoesNotExist($this->root . '/store/sub/.htaccess');
        self::assertFileDoesNotExist($this->root . '/a.txt');
    }

    #[Test]
    public function aNameAWebServerWouldRunIsRefused(): void
    {
        // Under uploads, a server without the deny rule (nginx with a common
        // `location ~ \.php$`, Apache with AllowOverride None) would run such
        // a file; Apache's mod_mime also reads an inner extension.
        $store = new WpPrivateFilesystem('acme', $this->root . '/store');

        foreach (['shell.php', 'sub/a.PHP', 'a.phtml', 'a.php5', 'a.php8', 'a.phar', 'a.pht', 'a.phps', 'a.php.txt', 'a.cgi', 'a.shtml', 'a.asp', 'a.aspx', 'a.php/b.txt'] as $path) {
            $this->assertRefused(static fn () => $store->write($path, '<?php echo 1;'), $path);
        }

        $store->write('report.txt', 'x');
        $store->write('archive.tar.gz', 'x');
        $store->write('sub/photo.jpeg', 'x');
        $store->write('phpinfo.txt', 'x');
        self::assertTrue($store->exists('phpinfo.txt'));
        self::assertFileDoesNotExist($this->root . '/store/shell.php');
        self::assertFileDoesNotExist($this->root . '/store/a.php.txt');
    }

    #[Test]
    public function aNameWindowsWouldTrimIntoAnotherExtensionIsRefused(): void
    {
        // Windows strips a trailing space or dot and reads `name:stream` as
        // an alternate data stream of `name`, so each of these would create
        // or write `shell.php` there.
        $store = new WpPrivateFilesystem('acme', $this->root . '/store');

        foreach (['shell.php ', 'shell.php.', 'shell.php. .', 'sub /a.txt', 'sub./a.txt', 'shell.php::$DATA', 'a.txt:hidden', 'C:a.txt'] as $path) {
            $this->assertRefused(static fn () => $store->write($path, '<?php echo 1;'), json_encode($path) ?: $path);
        }

        $store->write('a b.txt', 'x');
        $store->write('v1-2.txt', 'x');
        self::assertTrue($store->exists('a b.txt'));
        self::assertSame(['a b.txt', 'index.php', 'v1-2.txt', 'web.config'], array_values(array_filter(scandir($this->root . '/store') ?: [], static fn (string $name): bool => !str_starts_with($name, '.'))));
    }

    #[Test]
    public function aNameABrowserWouldRenderAsAPageIsRefused(): void
    {
        // Served from the site's own origin, a stored page or SVG would run
        // its script as the site; an inner extension counts as above.
        $store = new WpPrivateFilesystem('acme', $this->root . '/store');

        foreach (['page.html', 'sub/PAGE.HTM', 'a.xhtml', 'a.xht', 'image.svg', 'image.svgz', 'feed.xml', 'a.xsl', 'a.html.bak'] as $path) {
            $this->assertRefused(static fn () => $store->write($path, '<script>alert(1)</script>'), $path);
        }

        $store->write('htmlish.txt', 'x');
        self::assertFileDoesNotExist($this->root . '/store/page.html');
        self::assertFileDoesNotExist($this->root . '/store/image.svg');
    }

    #[Test]
    public function onlyANameWhoseEveryExtensionIsOnTheInertListIsStored(): void
    {
        // A server that skips the deny rule serves a stored file by its
        // extension: Apache sends application/*+xml for xslt, rdf, atom,
        // mathml, wsdl or kml (an XHTML element in it runs script), and no
        // Content-Type at all for a name without an extension or with one it
        // does not know, which the browser sniffs as HTML. A `pl`, `py` or
        // `jsp` may be mapped to a handler. Only the inert list is stored.
        $store = new WpPrivateFilesystem('acme', $this->root . '/store');

        foreach ([
            'report.xslt', 'feed.rdf', 'a.atom', 'x.mathml', 's.wsdl', 'm.kml', 'f.rss', 'u.xul', 'p.xspf', 'page', 'sub/page', 'page.foo',
            'notes.md', 'key.pem', 'a.webp', 'a.pl', 'a.py', 'a.jsp', 'a.js', 'a.css', 'a.swf', 'page.html.gz', 'image.svg.gz', 'a.foo.txt',
            'v1.2.txt', 'a.TXT.xslt', 'dir.d/a.txt',
            // Debian and Ubuntu Apache read /etc/mime.types of media-types,
            // which has no `log`: the file goes out with no Content-Type.
            'report.log', 'a.LOG', 'report.log.gz', 'report.log.txt',
        ] as $path) {
            $this->assertRefused(static fn () => $store->write($path, '<html><script>alert(1)</script>'), $path);
        }

        foreach (['a.txt', 'a.csv', 'a.json', 'a.pdf', 'a.png', 'a.jpg', 'a.jpeg', 'a.gif', 'a.zip', 'a.tar', 'a.gz', 'a.bin', 'a.tar.gz', 'a.json.gz', 'A.TXT', 'sub/b.Json'] as $path) {
            $store->write($path, 'x', replace: true);
            self::assertSame('x', $store->read($path), $path);
        }

        self::assertFileDoesNotExist($this->root . '/store/page');
        self::assertFileDoesNotExist($this->root . '/store/report.xslt');
        self::assertFileDoesNotExist($this->root . '/store/report.log');

        // Pinned: each one is typed by Apache's own mime.types, by Debian's
        // /etc/mime.types (media-types), by nginx and by IIS. A new one is
        // checked against all of them first.
        self::assertSame(
            ['txt', 'csv', 'json', 'pdf', 'png', 'jpg', 'jpeg', 'gif', 'zip', 'tar', 'gz', 'bin'],
            (new ReflectionClassConstant(WpPrivateFilesystem::class, 'STORED_EXTENSIONS'))->getValue(),
        );
    }

    #[Test]
    public function theDenyFilesAlsoForbidSniffingAndInlineRendering(): void
    {
        // Where the server reads them and has the module, a file that is
        // served anyway is a download with its declared type, never a page.
        (new WpPrivateFilesystem('acme', $this->root . '/store'))->write('a.txt', 'x');

        $htaccess = (string) file_get_contents($this->root . '/store/.htaccess');
        self::assertMatchesRegularExpression('/<IfModule mod_headers\.c>\s+Header always set X-Content-Type-Options "nosniff"\s+Header always set Content-Disposition "attachment"\s+<\/IfModule>/', $htaccess);

        $webConfig = simplexml_load_string((string) file_get_contents($this->root . '/store/web.config'));
        self::assertNotFalse($webConfig);
        $headers = [];

        foreach ($webConfig->xpath('/configuration/system.webServer/httpProtocol/customHeaders/add') ?: [] as $header) {
            $headers[(string) $header['name']] = (string) $header['value'];
        }

        self::assertSame(['X-Content-Type-Options' => 'nosniff', 'Content-Disposition' => 'attachment'], $headers);
    }

    private function assertRefused(Closure $call, string $label = ''): void
    {
        try {
            $call();
        } catch (MiddagInfrastructureException) {
            $this->addToAssertionCount(1);

            return;
        }

        self::fail('Not refused: ' . $label);
    }
}
