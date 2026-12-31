<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Runtime;

use InvalidArgumentException;
use Middag\WordPress\Filesystem\WpPrivateFilesystem;

/**
 * A directory of the adapter that the web server must never serve and that
 * no other local user may change: the dump of the compiled container
 * ({@see WpContainerCache}) and the protected store of a plugin
 * ({@see WpPrivateFilesystem}) both live in
 * one (WP-011, "Compiled container and its dump", controls b and d).
 *
 * Control b: the directory holds three deny files, an empty `index.php`, an
 * `.htaccess` that denies every request (Apache 2.4 and 2.2) and a
 * `web.config` that denies every request (IIS); both also send
 * `X-Content-Type-Options: nosniff` and `Content-Disposition: attachment`
 * (on Apache with `mod_headers`), so a file served anyway is a download. An
 * existing deny file is kept, and nginx needs the `location` rule the
 * documentation lists.
 *
 * Control d: the directory is created `0750` and its files `0640`. A
 * directory is refused when it is a symbolic link, when the group can write
 * it or others can access it (`& 0027`; setuid, setgid and sticky are not
 * judged), when it is configured with a `..` segment, when it is inside a
 * plugins directory, the plugin's own directory or a system temporary
 * directory, when an ancestor is writable by others without the sticky bit
 * or owned by a user other than the PHP process and root, or when another
 * user than the PHP process owns it. The rules hold for the configured path
 * and for the path it resolves to, and the caller works through the resolved
 * path that was checked.
 *
 * @internal
 */
final readonly class WpPrivateDirectory
{
    public const int DIRECTORY_MODE = 0o750;

    public const int FILE_MODE = 0o640;

    /** The deny files every private directory holds. */
    public const array DENY_FILES = ['index.php', '.htaccess', 'web.config'];

    /** The mode bits a private directory may not have: nothing for others, no write for the group. */
    private const int DIRECTORY_REFUSED_BITS = 0o027;

    /** The mode bits a private file may not have: write for the group or for others. */
    private const int FILE_REFUSED_BITS = 0o022;

    private const string SLUG_PATTERN = '/^[a-z0-9][a-z0-9_-]*$/';

    private const string HTACCESS = <<<'TXT'
        # middag-io/wordpress: no file of this directory is served.
        <IfModule mod_authz_core.c>
            Require all denied
        </IfModule>
        <IfModule !mod_authz_core.c>
            Order allow,deny
            Deny from all
        </IfModule>
        # A file served anyway is a download of its declared type, never a page.
        <IfModule mod_headers.c>
            Header always set X-Content-Type-Options "nosniff"
            Header always set Content-Disposition "attachment"
        </IfModule>

        TXT;

    private const string WEB_CONFIG = <<<'TXT'
        <?xml version="1.0" encoding="UTF-8"?>
        <!-- middag-io/wordpress: no file of this directory is served. -->
        <configuration>
            <system.webServer>
                <security>
                    <authorization>
                        <remove users="*" roles="" verbs="" />
                        <add accessType="Deny" users="*" />
                    </authorization>
                </security>
                <httpProtocol>
                    <customHeaders>
                        <add name="X-Content-Type-Options" value="nosniff" />
                        <add name="Content-Disposition" value="attachment" />
                    </customHeaders>
                </httpProtocol>
            </system.webServer>
        </configuration>

        TXT;

    /**
     * @param null|string $directory the configured path; null or empty is never usable
     * @param null|string $basePath  the plugin's own directory, refused as a place
     */
    public function __construct(
        private ?string $directory,
        private ?string $basePath,
        private WpDumpDirectoryProbe $probe,
    ) {}

    /**
     * `<uploads basedir>/<area>/<slug><suffix>`, or null when the uploads
     * directory is missing, reported with an error, not writable, or inside
     * the plugins or the system temporary directory. It never falls back to
     * another place.
     *
     * @throws InvalidArgumentException when the slug is not `^[a-z0-9][a-z0-9_-]*$`
     */
    public static function underUploads(string $area, string $pluginSlug, string $suffix = ''): ?string
    {
        if (preg_match(self::SLUG_PATTERN, $pluginSlug) !== 1) {
            throw new InvalidArgumentException('The plugin slug must match ^[a-z0-9][a-z0-9_-]*$.');
        }

        $uploads = wp_upload_dir(null, false);
        $basedir = \is_array($uploads) ? ($uploads['basedir'] ?? null) : null;

        if (!\is_string($basedir) || $basedir === '' || !empty($uploads['error'])) {
            return null;
        }

        $real = realpath($basedir);

        if ($real === false || !is_dir($real) || !is_writable($real)) {
            return null;
        }

        if (self::isUnder($real, [...self::pluginRoots(), ...(new WpDumpDirectoryProbe())->temporaryDirectories()])) {
            return null;
        }

        return rtrim($basedir, '/') . '/' . $area . '/' . $pluginSlug . $suffix;
    }

    /**
     * The plugin slug of a plugin main file: its directory name, lowercased,
     * with every run of characters outside `[a-z0-9_-]` written as `-`, and
     * `plugin` when nothing is left. A plugin asks {@see WpPluginOptions::pluginSlug()}.
     */
    public static function pluginSlug(string $pluginFile): string
    {
        $slug = ltrim((string) preg_replace('/[^a-z0-9_-]+/', '-', strtolower(basename(\dirname($pluginFile)))), '-_');

        return $slug === '' ? 'plugin' : $slug;
    }

    /**
     * Create the directory and its deny files and return the resolved path
     * that passed every check, or null when it is refused.
     */
    public function prepare(): ?string
    {
        if ($this->directory === null || $this->directory === '' || self::hasParentSegment($this->directory)) {
            return null;
        }

        $directory = rtrim($this->directory, '/');
        $roots = self::pluginRoots();

        if ($this->basePath !== null && $this->basePath !== '') {
            $roots[] = $this->basePath;
        }

        $refused = [...$roots, ...$this->probe->temporaryDirectories()];

        foreach ([$this->absolute($directory), $this->nearestReal($directory)] as $place) {
            if (self::isUnder($place, $refused) || $this->underUnsafeAncestor($place)) {
                return null;
            }
        }

        if (!is_dir($directory) && !is_link($directory)) {
            $umask = umask(0o027);

            try {
                if (!@mkdir($directory, self::DIRECTORY_MODE, true) && !is_dir($directory)) {
                    return null;
                }
            } finally {
                umask($umask);
            }
        }

        $real = $this->checked();

        if ($real === null || !is_writable($real)) {
            return null;
        }

        foreach (['index.php' => "<?php\n", '.htaccess' => self::HTACCESS, 'web.config' => self::WEB_CONFIG] as $name => $content) {
            $file = $real . '/' . $name;

            if (is_link($file)) {
                return null;
            }

            if (!is_file($file)) {
                if (file_put_contents($file, $content, LOCK_EX) === false) {
                    return null;
                }

                chmod($file, self::FILE_MODE);
            }
        }

        return $real;
    }

    /**
     * The resolved path of the directory when it exists and passes control d;
     * null otherwise. The caller reads and writes through this path only.
     */
    public function checked(): ?string
    {
        $directory = $this->directory === null ? '' : rtrim($this->directory, '/');

        if ($directory === '' || self::hasParentSegment($directory) || is_link($directory) || !is_dir($directory)) {
            return null;
        }

        $real = realpath($directory);

        if ($real === false || !is_dir($real) || is_link($real)) {
            return null;
        }

        $perms = fileperms($real);

        if ($perms === false || ($perms & self::DIRECTORY_REFUSED_BITS) !== 0) {
            return null;
        }

        $temporary = $this->probe->temporaryDirectories();

        foreach ([$this->absolute($directory), $real] as $place) {
            if (self::isUnder($place, $temporary) || $this->underUnsafeAncestor($place)) {
                return null;
            }
        }

        $user = $this->probe->processUser();

        return $user === null || $this->probe->ownerOf($real) === $user ? $real : null;
    }

    /**
     * Whether a file in the directory is refused: a symbolic link, writable
     * by the group or by others, or owned by another user than the PHP
     * process (when the posix functions can tell; an owner that cannot be
     * read is refused then).
     */
    public function refusesFile(string $file): bool
    {
        if (is_link($file)) {
            return true;
        }

        $perms = @fileperms($file);

        if ($perms === false || ($perms & self::FILE_REFUSED_BITS) !== 0) {
            return true;
        }

        $user = $this->probe->processUser();

        return $user !== null && $this->probe->ownerOf($file) !== $user;
    }

    /**
     * Gives a file of the directory a second name, if that name is free: the
     * disk makes it or refuses it, in one step.
     */
    public function makesHardLink(string $from, string $to): bool
    {
        return $this->probe->hardLink($from, $to);
    }

    /**
     * Whether a sub-directory of the checked directory is refused: a
     * symbolic link, open to others or writable by the group, or owned by
     * another user than the PHP process.
     */
    public function refusesSubdirectory(string $directory): bool
    {
        if (is_link($directory) || !is_dir($directory)) {
            return true;
        }

        $perms = @fileperms($directory);

        if ($perms === false || ($perms & self::DIRECTORY_REFUSED_BITS) !== 0) {
            return true;
        }

        $user = $this->probe->processUser();

        return $user !== null && $this->probe->ownerOf($directory) !== $user;
    }

    /**
     * Whether the path has a `..` segment: `mkdir()` would create the
     * directories before it, wherever they are, before any check could
     * refuse the resolved place.
     */
    public static function hasParentSegment(string $path): bool
    {
        return \in_array('..', preg_split('#[/\\\]#', $path) ?: [], true);
    }

    /**
     * @param list<string> $roots
     */
    public static function isUnder(string $path, array $roots): bool
    {
        foreach ($roots as $root) {
            // The root as named and as resolved: the path checked may be either.
            $real = realpath($root);

            foreach (array_unique([rtrim($root, '/'), rtrim($real === false ? $root : $real, '/')]) as $form) {
                if ($form !== '' && ($path === $form || str_starts_with($path, $form . '/'))) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private static function pluginRoots(): array
    {
        $roots = [];

        foreach (['WP_PLUGIN_DIR', 'WPMU_PLUGIN_DIR'] as $constant) {
            if (\defined($constant) && \is_string(\constant($constant)) && \constant($constant) !== '') {
                $roots[] = (string) \constant($constant);
            }
        }

        return $roots;
    }

    /**
     * The path made absolute against the working directory, without
     * resolving any symbolic link: the configured path as PHP will walk it.
     */
    private function absolute(string $path): string
    {
        if (str_starts_with($path, '/') || preg_match('#^[A-Za-z]:[\\\/]#', $path) === 1) {
            return $path;
        }

        $cwd = getcwd();

        return ($cwd === false ? '' : rtrim($cwd, '/')) . '/' . $path;
    }

    /**
     * Whether an ancestor of the path, up to the filesystem root, is writable
     * by others without the sticky bit, or (when the process user is known)
     * owned by a user other than the process user and root: either way
     * another local user could rename the directory away and put their own
     * in its place. An ancestor that does not exist yet, or whose owner
     * cannot be read, is not judged by its owner.
     */
    private function underUnsafeAncestor(string $path): bool
    {
        $parent = \dirname($path);
        $user = $this->probe->processUser();

        while (true) {
            $perms = @fileperms($parent);

            if ($perms !== false && ($perms & 0o002) !== 0 && ($perms & 0o1000) === 0) {
                return true;
            }

            $owner = $user === null ? null : $this->probe->ownerOf($parent);

            if (!\in_array($owner, [null, 0, $user], true)) {
                return true;
            }

            $next = \dirname($parent);

            if ($next === $parent) {
                return false;
            }

            $parent = $next;
        }
    }

    /**
     * The real path of the path, or of its nearest existing ancestor followed by the rest.
     */
    private function nearestReal(string $path): string
    {
        $rest = '';

        while (!\in_array($path, ['', '/', '.'], true)) {
            $real = realpath($path);

            if ($real !== false) {
                return $real . $rest;
            }

            $rest = '/' . basename($path) . $rest;
            $path = \dirname($path);
        }

        return $path . $rest;
    }
}
