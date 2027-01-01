<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Filesystem;

use Middag\Framework\Exception\MiddagConflictException;
use Middag\Framework\Exception\MiddagInfrastructureException;
use Middag\Framework\Filesystem\ContentsChangedException;
use Middag\Framework\Filesystem\Contract\FilesystemInterface;
use Middag\Framework\Filesystem\Contract\OpenFileInterface;
use Middag\Framework\Filesystem\DigestMismatchException;
use Middag\Framework\Filesystem\LocalFilesystem;
use Middag\Framework\Filesystem\UnsafeStoreException;
use Middag\WordPress\Runtime\WpDumpDirectoryProbe;
use Middag\WordPress\Runtime\WpPrivateDirectory;
use ReflectionClass;

/**
 * The protected store of a plugin: the WordPress end of the framework
 * filesystem port (WP-006, row 8).
 *
 * The store is a private directory with the controls of the container dump
 * (WP-011, controls b and d): three deny files (`index.php`, `.htaccess`,
 * `web.config`) and the nginx rule the documentation lists; directories
 * `0750` and files `0640`; no symbolic link, no directory the group can
 * write or others can access, no directory another user owns, never inside a
 * plugins directory, the plugin's own directory or a system temporary
 * directory. The default is `<uploads basedir>/middaglib-private/<plugin
 * slug>-<segment>`, where the segment is 128 random bits the site draws
 * once (the option {@see self::SEGMENT_OPTION}), so no URL of a stored
 * file can be guessed from the public plugin slug; the area directory
 * holds the deny files too, so it lists no store. A plugin passes another directory as
 * `WpPluginOptions::$privateDirectory`, which it exposes as a constant and
 * points outside the web root where the host allows it.
 *
 * A path is relative to the store. A path with a NUL byte or a `..` segment,
 * a segment that starts with a dot (an `.htaccess` or a `.user.ini` would
 * reconfigure the web server or PHP for its directory) and a segment named
 * `web.config` or `index.php` are refused, so no write can lift the deny
 * files. So is a segment that ends with a space or a dot or holds a colon,
 * which Windows would trim or read as a stream into another name.
 *
 * A name is stored only when it has an extension and every one of its
 * extensions, in any segment and in any position (`a.php.txt`,
 * `page.html.gz`, which Apache's `mod_mime` maps too), is on an inert list:
 * `txt`, `csv`, `json`, `pdf`, `png`, `jpg`, `jpeg`, `gif`, `zip`, `tar`,
 * `gz` and `bin`. Each of them is mapped by the stock types of Apache
 * (its own `mime.types` and the `/etc/mime.types` of Debian and Ubuntu),
 * nginx and IIS to a type a browser shows as text, an image, a PDF or a
 * download, never as a page of the site, and to no script handler (`log`
 * is not: Debian's `/etc/mime.types` has no entry for it). A
 * name without an extension and any other extension are refused: Apache
 * sends no Content-Type for a name it cannot map, which the browser sniffs
 * as HTML; it sends `application/*+xml` for `xslt`, `rdf`, `atom`,
 * `mathml`, `wsdl` or `kml`, whose XHTML elements run script; and a site
 * may map `php`, `phtml`, `pl`, `py`, `cgi`, `jsp`, `asp` and the like to
 * a handler. So a server that skips the deny rule still has no script to
 * run and no same-origin page to serve. Where the server reads the deny
 * files and has the module, they also send `X-Content-Type-Options:
 * nosniff` and `Content-Disposition: attachment`. A symbolic link anywhere
 * under the store, a file the group or others can write and a file another
 * user owns are refused. A write goes to a temporary file in the same
 * directory and takes its name only at the end, so the file exists whole or
 * does not exist. The exception is a folder that accepts no new file, when the
 * plugin accepted that risk. A path that already has a file is refused, unless the call
 * asks to replace it ({@see self::write()}).
 *
 * The store gives no confidentiality or integrity beyond the web
 * server's denial and the file modes: nothing is encrypted and nothing
 * carries a MAC. A plugin encrypts a secret itself before it writes it.
 *
 * Without a usable directory every call throws
 * {@see MiddagInfrastructureException}: the store never falls back to an
 * unprotected place.
 *
 * @api
 */
final class WpPrivateFilesystem implements FilesystemInterface
{
    /** The directory under uploads that holds the stores of every plugin. */
    public const string AREA = 'middaglib-private';

    /**
     * The option that holds the random segment of the default store
     * directories of the site, drawn once and never autoloaded.
     */
    public const string SEGMENT_OPTION = 'middaglib_private_store_segment';

    /** The shape of the segment: 128 random bits in lowercase hex. */
    private const string SEGMENT_PATTERN = '/^[a-f0-9]{32}$/D';

    /**
     * The inert extensions: each is mapped by the stock types of Apache
     * (`mime.types`, and `AddType application/x-gzip .gz` in the stock
     * `httpd.conf`), of Debian and Ubuntu Apache (`/etc/mime.types` of
     * `media-types`, and `mime.conf`; it has no `log`, so a `.log` goes out
     * with no Content-Type and is sniffed), nginx and IIS to text, an
     * image, a PDF, an archive or
     * `application/octet-stream`, which a browser never renders as a page
     * of the site, and to no handler. Any other extension, and a name
     * without one, is refused.
     */
    private const array STORED_EXTENSIONS = ['txt', 'csv', 'json', 'pdf', 'png', 'jpg', 'jpeg', 'gif', 'zip', 'tar', 'gz', 'bin'];

    /** How often a write looks for what a process that died left. */
    private const int SWEEP_ONE_IN = 100;

    private const int ONE_DAY = 86_400;

    // Set once, by initialize(), from the constructor or from withProbe().
    private string $pluginSlug;

    private WpPrivateDirectory $place;

    private bool $acceptNotInOneStep;

    private bool $compareAfterWrite;

    private bool $acceptNotWhole;

    /** The area of the default directory, which gets the deny files too; null for an override. */
    private ?WpPrivateDirectory $area;

    /**
     * @param string      $pluginSlug         the plugin slug (`^[a-z0-9][a-z0-9_-]*$`), the store's name under uploads
     * @param null|string $directory          the plugin's override; the uploads default when null
     * @param null|string $basePath           the plugin's own directory, never a place for the store
     * @param bool        $acceptNotInOneStep accept that, on a disk with no hard links or a PHP with `link()` disabled, two writes of one new path at the same instant may lose one
     * @param bool        $compareAfterWrite  read each file back after it is written and compare its SHA-256 with the contents that were given; one that differs is a {@see ContentsChangedException}. It costs one more read of the file; false turns it off
     * @param bool        $acceptNotWhole     accept that, in a folder that accepts no new file, a write goes straight into the file that is there, and one that stops halfway leaves half of it
     */
    public function __construct(string $pluginSlug, ?string $directory = null, ?string $basePath = null, bool $acceptNotInOneStep = false, bool $compareAfterWrite = true, bool $acceptNotWhole = false)
    {
        $this->initialize($pluginSlug, $directory, $basePath, new WpDumpDirectoryProbe(), $acceptNotInOneStep, $compareAfterWrite, $acceptNotWhole);
    }

    /**
     * The same store with a probe that answers for the system (process user,
     * owner of a path, temporary directories). Not part of the `@api`
     * signature.
     *
     * @internal tests only
     */
    public static function withProbe(string $pluginSlug, ?string $directory, ?string $basePath, WpDumpDirectoryProbe $probe, bool $acceptNotInOneStep = false): self
    {
        $store = (new ReflectionClass(self::class))->newInstanceWithoutConstructor();
        $store->initialize($pluginSlug, $directory, $basePath, $probe, $acceptNotInOneStep);

        return $store;
    }

    /**
     * `<uploads basedir>/middaglib-private/<plugin slug>-<segment>`, or null
     * when the uploads directory is missing, not writable, or inside the
     * plugins or a system temporary directory, or when the site's segment
     * cannot be read or has another shape.
     */
    public static function defaultDirectory(string $pluginSlug): ?string
    {
        $segment = self::segment();

        return $segment === null ? null : WpPrivateDirectory::underUploads(self::AREA, $pluginSlug, '-' . $segment);
    }

    public function exists(string $path): bool
    {
        $file = $this->resolve($path, false);

        return is_file($file) && !is_link($file);
    }

    public function read(string $path): string
    {
        $file = $this->readable($path);
        $contents = @file_get_contents($file);

        if ($contents === false) {
            throw new MiddagInfrastructureException(sprintf('File "%s" of the protected store of "%s" could not be read.', $path, $this->pluginSlug));
        }

        return $contents;
    }

    /**
     * An open file holds the version that was opened: a write puts another
     * file in its place and does not touch it.
     */
    public function open(string $path): OpenFileInterface
    {
        $file = $this->readable($path);

        // The rules of this store are checked; the framework's store opens the file.
        return (new LocalFilesystem(\dirname($file)))->open(basename($file));
    }

    /**
     * Without `$replace`, the file takes its name with a hard link, which the
     * disk itself refuses when the name is taken: of two writes of one path at
     * the same instant, exactly one is kept. Where the disk or PHP makes no
     * hard link, such a write is refused, unless the store was built to accept
     * that risk.
     *
     * @throws ContentsChangedException      when the store gives back other contents than the ones given
     * @throws DigestMismatchException       when `$sha256` was given and is not the one of the contents
     * @throws MiddagConflictException       when the path has a file and the call does not ask to replace it
     * @throws UnsafeStoreException          when the store cannot refuse a taken path in one step, or its folder takes no new file
     * @throws MiddagInfrastructureException when the path is refused or the file cannot be written
     */
    public function write(string $path, string $contents, bool $replace = false, ?string $sha256 = null): void
    {
        DigestMismatchException::check($contents, $sha256);
        $file = $this->resolve($path, true);

        if (is_link($file) || (file_exists($file) && !is_file($file))) {
            throw new MiddagInfrastructureException(sprintf('File "%s" of the protected store of "%s" is refused: not a regular file.', $path, $this->pluginSlug));
        }

        $directory = \dirname($file);
        // Owner only while the contents are written; the final mode is set
        // before the rename.
        $umask = umask(0o077);

        try {
            $this->sweep($directory);
            $temporary = $this->temporaryPath($directory);
            $handle = @fopen($temporary, 'x');

            if ($handle === false) {
                if (is_writable($directory)) {
                    throw $this->unwritten($path);
                }

                $this->writeInPlace($path, $file, $contents, $replace);

                return;
            }

            fclose($handle);

            try {
                // A short write returns fewer bytes and no error.
                if (@file_put_contents($temporary, $contents, LOCK_EX) !== \strlen($contents)) {
                    throw $this->unwritten($path);
                }

                $this->assertArrived($temporary, $contents);

                if (!@chmod($temporary, WpPrivateDirectory::FILE_MODE)) {
                    throw $this->unwritten($path);
                }

                if (!($replace ? @rename($temporary, $file) : $this->takeFreeName($temporary, $file))) {
                    throw $this->unwritten($path);
                }
            } finally {
                @unlink($temporary);
            }
        } finally {
            umask($umask);
        }
    }

    public function delete(string $path): void
    {
        $file = $this->resolve($path, false);

        if (is_link($file)) {
            throw new MiddagInfrastructureException(sprintf('File "%s" of the protected store of "%s" is refused: a symbolic link.', $path, $this->pluginSlug));
        }

        if (!is_file($file)) {
            return;
        }

        if (!@unlink($file)) {
            throw new MiddagInfrastructureException(sprintf('File "%s" of the protected store of "%s" could not be deleted.', $path, $this->pluginSlug));
        }
    }

    /**
     * No temporary file can be made in the folder: the file itself is the only way
     * left, and a write that stops halfway leaves half of it.
     *
     * @throws UnsafeStoreException when the store was not built to accept that
     */
    private function writeInPlace(string $path, string $file, string $contents, bool $replace): void
    {
        if (!$this->acceptNotWhole) {
            throw UnsafeStoreException::notWhole();
        }

        if (!$replace || !is_file($file)) {
            $created = @fopen($file, 'x');

            if ($created === false) {
                throw is_file($file) ? new MiddagConflictException('There is already a file with this name in the protected store. Nothing was written.') : $this->unwritten($path);
            }

            fclose($created);
            @chmod($file, WpPrivateDirectory::FILE_MODE);
        }

        // The same rules of a read: never through a link, nor into a file of another user.
        if ($this->place->refusesFile($file) || @file_put_contents($file, $contents, LOCK_EX) !== \strlen($contents)) {
            throw $this->unwritten($path);
        }

        $this->assertArrived($file, $contents);
    }

    /**
     * The file holds what was given to write, unless the plugin turned the
     * comparison off. It proves what the system gives back to a read, which may still
     * come from its memory and not from the disk.
     *
     * @throws ContentsChangedException when it holds something else
     */
    private function assertArrived(string $path, string $contents): void
    {
        if ($this->compareAfterWrite && @hash_file('sha256', $path) !== hash('sha256', $contents)) {
            throw new ContentsChangedException();
        }
    }

    /**
     * A process that dies in the middle of a write leaves its temporary file. One
     * write in a hundred looks for the ones of more than a day in its own folder,
     * because the look reads the whole folder.
     */
    private function sweep(string $directory): void
    {
        if (random_int(1, self::SWEEP_ONE_IN) !== 1) {
            return;
        }

        foreach (@scandir($directory) ?: [] as $name) {
            $left = $directory . '/' . $name;

            if (preg_match('/^\.wp-store-[0-9a-f]{16}\.bin$/D', $name) === 1 && !is_link($left) && is_file($left) && (int) @filemtime($left) < time() - self::ONE_DAY) {
                @unlink($left);
            }
        }
    }

    /**
     * Gives the temporary file the name of the target, if the name is free.
     * The hard link is the step; the reason of a refusal is looked for after.
     */
    private function takeFreeName(string $temporary, string $file): bool
    {
        // Twice, because who held the name may have left between the refusal and the look.
        for ($attempt = 1; $attempt <= 2; ++$attempt) {
            if ($this->place->makesHardLink($temporary, $file)) {
                return true;
            }

            clearstatcache(true, $file);

            if (file_exists($file) || is_link($file)) {
                throw new MiddagConflictException('There is already a file with this name in the protected store. Nothing was written.');
            }
        }

        $probe = $this->temporaryPath(\dirname($temporary));

        if ($this->place->makesHardLink($temporary, $probe)) {
            @unlink($probe);

            // The disk has the step and refused this name for another reason, such as its length.
            return false;
        }

        if (!$this->acceptNotInOneStep) {
            throw UnsafeStoreException::notInOneStep();
        }

        return @rename($temporary, $file);
    }

    /**
     * The absolute path of a file that is there and passes the file rules.
     *
     * @throws MiddagInfrastructureException when it is missing or refused
     */
    private function readable(string $path): string
    {
        $file = $this->resolve($path, false);

        if (!is_file($file) && !is_link($file)) {
            throw new MiddagInfrastructureException(sprintf('File "%s" not found in the protected store of "%s".', $path, $this->pluginSlug));
        }

        if ($this->place->refusesFile($file)) {
            throw new MiddagInfrastructureException(sprintf('File "%s" of the protected store of "%s" is refused: a symbolic link, writable by the group or others, or owned by another user.', $path, $this->pluginSlug));
        }

        return $file;
    }

    private function unwritten(string $path): MiddagInfrastructureException
    {
        return new MiddagInfrastructureException(sprintf('File "%s" of the protected store of "%s" could not be written.', $path, $this->pluginSlug));
    }

    /**
     * A new name for the file a write fills before it takes its name, in the same
     * directory so that step is atomic. It ends in an inert extension: the
     * directory may be served, and a name without an extension could be sent
     * without a type for a browser to sniff while the write runs.
     */
    private function temporaryPath(string $directory): string
    {
        return $directory . '/.wp-store-' . bin2hex(random_bytes(8)) . '.bin';
    }

    /**
     * The random segment of the site, drawn with `random_bytes()` and stored
     * the first time; null when the stored value has another shape.
     */
    private static function segment(): ?string
    {
        $stored = get_option(self::SEGMENT_OPTION);

        if ($stored === false) {
            // add_option() keeps a value another request stored first.
            add_option(self::SEGMENT_OPTION, bin2hex(random_bytes(16)), '', false);
            $stored = get_option(self::SEGMENT_OPTION);
        }

        return \is_string($stored) && preg_match(self::SEGMENT_PATTERN, $stored) === 1 ? $stored : null;
    }

    private function initialize(string $pluginSlug, ?string $directory, ?string $basePath, WpDumpDirectoryProbe $probe, bool $acceptNotInOneStep, bool $compareAfterWrite = true, bool $acceptNotWhole = false): void
    {
        $this->acceptNotWhole = $acceptNotWhole;
        $this->compareAfterWrite = $compareAfterWrite;
        $this->acceptNotInOneStep = $acceptNotInOneStep;
        $this->pluginSlug = $pluginSlug;
        $default = $directory === null ? self::defaultDirectory($pluginSlug) : null;
        $this->place = new WpPrivateDirectory($directory ?? $default, $basePath, $probe);
        $this->area = $default === null ? null : new WpPrivateDirectory(\dirname($default), $basePath, $probe);
    }

    /**
     * The absolute path of a store path under the checked directory. Every
     * existing directory between the store and the file must pass the
     * directory rules; with `$create`, missing ones are created `0750`. The
     * store directory and its deny files are made on the first call.
     *
     * @throws MiddagInfrastructureException when the path or a directory on it is refused
     */
    private function resolve(string $path, bool $create): string
    {
        $segments = $this->segments($path);
        // The area first: its deny files keep the store's name from a listing.
        $root = $this->area instanceof WpPrivateDirectory && $this->area->prepare() === null ? null : $this->place->prepare();

        if ($root === null) {
            throw new MiddagInfrastructureException(sprintf('The protected store of "%s" has no usable directory: it is missing, refused by its mode, owner or place, or not writable. Set WpPluginOptions::$privateDirectory to a private directory outside the web root.', $this->pluginSlug));
        }

        $current = $root;

        foreach (\array_slice($segments, 0, -1) as $segment) {
            $current .= '/' . $segment;

            if (!file_exists($current) && !is_link($current)) {
                if (!$create) {
                    continue;
                }

                $umask = umask(0o027);

                try {
                    if (!@mkdir($current, WpPrivateDirectory::DIRECTORY_MODE) && !is_dir($current)) {
                        throw new MiddagInfrastructureException(sprintf('A directory for "%s" in the protected store of "%s" could not be created.', $path, $this->pluginSlug));
                    }
                } finally {
                    umask($umask);
                }
            }

            if ((file_exists($current) || is_link($current)) && $this->place->refusesSubdirectory($current)) {
                throw new MiddagInfrastructureException(sprintf('A directory on "%s" in the protected store of "%s" is refused: a symbolic link, not a directory, open to others or writable by the group, or owned by another user.', $path, $this->pluginSlug));
            }
        }

        return $root . '/' . implode('/', $segments);
    }

    /**
     * @return non-empty-list<string>
     *
     * @throws MiddagInfrastructureException when the path is refused
     */
    private function segments(string $path): array
    {
        if (str_contains($path, "\0")) {
            throw new MiddagInfrastructureException('A path of the protected store holds a NUL byte.');
        }

        $segments = [];

        foreach (preg_split('#[/\\\]+#', $path) ?: [] as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }

            if ($segment === '..') {
                throw new MiddagInfrastructureException(sprintf('Path "%s" climbs out of the protected store.', $path));
            }

            $lower = strtolower($segment);

            if (str_starts_with($segment, '.') || $lower === 'web.config' || $lower === 'index.php') {
                throw new MiddagInfrastructureException(sprintf('Path "%s" names a dot file, web.config or index.php, which the protected store refuses.', $path));
            }

            // Windows strips a trailing space or dot and reads `name:stream`
            // as a stream of `name`: `a.php ` or `a.php::$DATA` writes `a.php`.
            if (str_ends_with($segment, ' ') || str_ends_with($segment, '.') || str_contains($segment, ':')) {
                throw new MiddagInfrastructureException(sprintf('Path "%s" has a segment that ends with a space or a dot or holds a colon, which the protected store refuses.', $path));
            }

            // Every extension, not only the last: Apache's mod_mime maps an inner one too.
            foreach (\array_slice(explode('.', $lower), 1) as $extension) {
                if (!\in_array($extension, self::STORED_EXTENSIONS, true)) {
                    throw new MiddagInfrastructureException(sprintf('Path "%s" has the extension ".%s", which is not on the inert list of the protected store (%s): a web server could run it or a browser could render it as a page.', $path, $extension, implode(', ', self::STORED_EXTENSIONS)));
                }
            }

            $segments[] = $segment;
        }

        if ($segments === []) {
            throw new MiddagInfrastructureException('A path of the protected store is empty.');
        }

        // Apache sends no Content-Type for a name it cannot map, and the browser sniffs it.
        if (!str_contains($segments[array_key_last($segments)], '.')) {
            throw new MiddagInfrastructureException(sprintf('Path "%s" names a file without an extension, which the protected store refuses: a server could send it without a type for the browser to sniff as a page.', $path));
        }

        return $segments;
    }
}
