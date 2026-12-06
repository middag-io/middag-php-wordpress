<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Filesystem;

use Middag\Framework\Exception\MiddagInfrastructureException;
use Middag\Framework\Filesystem\Contract\FilesystemInterface;
use Middag\WordPress\Runtime\WpDumpDirectoryProbe;
use Middag\WordPress\Runtime\WpPrivateDirectory;
use ReflectionClass;

/**
 * The protected store of a product: the WordPress end of the framework
 * filesystem port (WP-006, row 8).
 *
 * The store is a private directory with the controls of the container dump
 * (WP-011, controls b and d): three deny files (`index.php`, `.htaccess`,
 * `web.config`) and the nginx rule the documentation lists; directories
 * `0750` and files `0640`; no symbolic link, no directory the group can
 * write or others can access, no directory another user owns, never inside a
 * plugins directory, the plugin's own directory or a system temporary
 * directory. The default is `<uploads basedir>/middaglib-private/<plugin
 * slug>`; a product passes another directory as
 * `WpProductOptions::$privateDirectory`, which it exposes as a constant and
 * points outside the web root where the host allows it.
 *
 * A path is relative to the store. A path with a NUL byte or a `..` segment,
 * a segment that starts with a dot (an `.htaccess` or a `.user.ini` would
 * reconfigure the web server or PHP for its directory) and a segment named
 * `web.config` or `index.php` are refused, so no write can lift the deny
 * files. A segment with an extension a web server may run (`php`, `php5`,
 * `phtml`, `phar`, `pht`, `phps`, `cgi`, `shtml`, `asp`, `aspx`), in any
 * position (`a.php.txt`), is refused, so a server that skips the deny rule
 * still has no script to run. A symbolic link anywhere under the store, a file the group or others
 * can write and a file another user owns are refused. A write goes to a
 * temporary file in the same directory and is renamed into place.
 *
 * Without a usable directory every call throws
 * {@see MiddagInfrastructureException}: the store never falls back to an
 * unprotected place.
 *
 * @api
 */
final class WpPrivateFilesystem implements FilesystemInterface
{
    /** The directory under uploads that holds the stores of every product. */
    public const string AREA = 'middaglib-private';

    /** An extension a web server may run as a script (PHP, CGI, SSI, ASP). */
    private const string EXECUTABLE_EXTENSION = '/^(?:php\d*|phtml|pht|phps|phar|cgi|shtml|asp|aspx)$/';

    // Set once, by initialize(), from the constructor or from withProbe().
    private string $pluginSlug;

    private WpPrivateDirectory $place;

    /**
     * @param string      $pluginSlug the plugin slug (`^[a-z0-9][a-z0-9_-]*$`), the store's name under uploads
     * @param null|string $directory  the product's override; the uploads default when null
     * @param null|string $basePath   the plugin's own directory, never a place for the store
     */
    public function __construct(string $pluginSlug, ?string $directory = null, ?string $basePath = null)
    {
        $this->initialize($pluginSlug, $directory, $basePath, new WpDumpDirectoryProbe());
    }

    /**
     * The same store with a probe that answers for the system (process user,
     * owner of a path, temporary directories). Not part of the `@api`
     * signature.
     *
     * @internal tests only
     */
    public static function withProbe(string $pluginSlug, ?string $directory, ?string $basePath, WpDumpDirectoryProbe $probe): self
    {
        $store = (new ReflectionClass(self::class))->newInstanceWithoutConstructor();
        $store->initialize($pluginSlug, $directory, $basePath, $probe);

        return $store;
    }

    /**
     * `<uploads basedir>/middaglib-private/<plugin slug>`, or null when the
     * uploads directory is missing, not writable, or inside the plugins or a
     * system temporary directory.
     */
    public static function defaultDirectory(string $pluginSlug): ?string
    {
        return WpPrivateDirectory::underUploads(self::AREA, $pluginSlug);
    }

    public function exists(string $path): bool
    {
        $file = $this->resolve($path, false);

        return is_file($file) && !is_link($file);
    }

    public function read(string $path): string
    {
        $file = $this->resolve($path, false);

        if (!is_file($file) && !is_link($file)) {
            throw new MiddagInfrastructureException(sprintf('File "%s" not found in the protected store of "%s".', $path, $this->pluginSlug));
        }

        if ($this->place->refusesFile($file)) {
            throw new MiddagInfrastructureException(sprintf('File "%s" of the protected store of "%s" is refused: a symbolic link, writable by the group or others, or owned by another user.', $path, $this->pluginSlug));
        }

        $contents = @file_get_contents($file);

        if ($contents === false) {
            throw new MiddagInfrastructureException(sprintf('File "%s" of the protected store of "%s" could not be read.', $path, $this->pluginSlug));
        }

        return $contents;
    }

    public function write(string $path, string $contents): void
    {
        $file = $this->resolve($path, true);

        if (is_link($file) || (file_exists($file) && !is_file($file))) {
            throw new MiddagInfrastructureException(sprintf('File "%s" of the protected store of "%s" is refused: not a regular file.', $path, $this->pluginSlug));
        }

        $directory = \dirname($file);
        $umask = umask(0o027);

        try {
            $temporary = @tempnam($directory, '.wp-store-');

            if ($temporary === false || \dirname($temporary) !== $directory) {
                if (\is_string($temporary)) {
                    @unlink($temporary);
                }

                throw new MiddagInfrastructureException(sprintf('File "%s" of the protected store of "%s" could not be written.', $path, $this->pluginSlug));
            }

            if (@file_put_contents($temporary, $contents, LOCK_EX) === false || !@chmod($temporary, WpPrivateDirectory::FILE_MODE) || !@rename($temporary, $file)) {
                @unlink($temporary);

                throw new MiddagInfrastructureException(sprintf('File "%s" of the protected store of "%s" could not be written.', $path, $this->pluginSlug));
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

    private function initialize(string $pluginSlug, ?string $directory, ?string $basePath, WpDumpDirectoryProbe $probe): void
    {
        $this->pluginSlug = $pluginSlug;
        $this->place = new WpPrivateDirectory($directory ?? self::defaultDirectory($pluginSlug), $basePath, $probe);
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
        $root = $this->place->prepare();

        if ($root === null) {
            throw new MiddagInfrastructureException(sprintf('The protected store of "%s" has no usable directory: it is missing, refused by its mode, owner or place, or not writable. Set WpProductOptions::$privateDirectory to a private directory outside the web root.', $this->pluginSlug));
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

            // Every extension, not only the last: Apache's mod_mime maps an inner one too.
            foreach (\array_slice(explode('.', $lower), 1) as $extension) {
                if (preg_match(self::EXECUTABLE_EXTENSION, $extension) === 1) {
                    throw new MiddagInfrastructureException(sprintf('Path "%s" names a file a web server could run (".%s"), which the protected store refuses.', $path, $extension));
                }
            }

            $segments[] = $segment;
        }

        if ($segments === []) {
            throw new MiddagInfrastructureException('A path of the protected store is empty.');
        }

        return $segments;
    }
}
