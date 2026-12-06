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
use Middag\Framework\Kernel\Contract\HostComponentContextInterface;
use Psr\Container\ContainerInterface;
use RuntimeException;
use Symfony\Component\Config\ConfigCache;
use Symfony\Component\Config\Resource\ResourceInterface;

/**
 * The dump of a product's compiled container (WP-011, "Compiled container and
 * its dump").
 *
 * One file per key, named and classed after the component and the key
 * (`MiddagWpContainer_<component>_<tag>_<key>`, the tag a hash of the
 * component name, so each product prunes and clears only its own files), in a
 * directory that is never the plugin's nor the system temporary one. Five
 * controls hold: the file starts with the `ABSPATH` guard; the directory holds
 * three deny files (`index.php`, `.htaccess`, `web.config`) and the nginx rule
 * is documented; the dump holds no secret (`WpDumpParametersPass`);
 * directories are `0750`, files `0640`, and a directory is refused when it
 * is a symbolic link, writable by others, under an ancestor others can write
 * without the sticky bit or another user than the PHP process and root owns,
 * under a system temporary directory, owned by another user than the PHP
 * process, or configured with a `..` segment; the key is an HMAC under the site's
 * `wp_salt('auth')`. The place rules hold for the configured path and for
 * the path it resolves to, and the dump is read and written through the
 * resolved path that was checked, so a symbolic link in the configured path
 * swapped after the check changes nothing.
 *
 * @api
 */
final readonly class WpContainerCache
{
    public const string ABSPATH_GUARD = "defined('ABSPATH') || exit;";

    public const int DIRECTORY_MODE = 0o750;

    public const int FILE_MODE = 0o640;

    private const string CLASS_PREFIX = 'MiddagWpContainer_';

    private const string KEY_PATTERN = '/^[0-9a-f]{16}$/';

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
            </system.webServer>
        </configuration>

        TXT;

    private string $className;

    private WpDumpDirectoryProbe $probe;

    /**
     * @param string                    $key   {@see keyFor()} of the six values
     * @param bool                      $debug turns resource tracking on: the dump refreshes when a tracked source changes
     * @param null|WpDumpDirectoryProbe $probe what the system answers about a directory; the system itself when null (tests only)
     */
    public function __construct(
        private HostComponentContextInterface $component,
        private ?string $directory,
        string $key,
        private bool $debug,
        ?WpDumpDirectoryProbe $probe = null,
    ) {
        if (preg_match(self::KEY_PATTERN, $key) !== 1) {
            throw new InvalidArgumentException('The container dump key must be 16 lowercase hex characters, from WpContainerCache::keyFor().');
        }

        $this->probe = $probe ?? new WpDumpDirectoryProbe();

        $this->className = $this->componentPrefix() . $key;
    }

    /**
     * The first 16 hex characters of an HMAC-SHA-256 under `wp_salt('auth')`
     * over the six values. The salt is a secret of the site that is never
     * written into the dump, so the next file name cannot be computed by a
     * party that can only write to the directory.
     */
    public static function keyFor(
        string $componentName,
        string $pluginVersion,
        string $environment,
        bool $debug,
        string $basePath,
        string $libraryFingerprint,
    ): string {
        $data = json_encode([$componentName, $pluginVersion, $environment, $debug, $basePath, $libraryFingerprint], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

        return substr(hash_hmac('sha256', $data, wp_salt('auth')), 0, 16);
    }

    /**
     * `<uploads basedir>/middaglib-cache/<slug>/container`, or null when the
     * uploads directory is missing, not writable, or inside the plugins or
     * the system temporary directory. It never falls back to another place.
     */
    public static function defaultDirectory(string $pluginSlug): ?string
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

        return rtrim($basedir, '/') . '/middaglib-cache/' . $pluginSlug . '/container';
    }

    /**
     * The class name the dump declares: the component and the key.
     */
    public function className(): string
    {
        return $this->className;
    }

    /**
     * The dump file of this key, or null without a directory.
     */
    public function path(): ?string
    {
        return $this->directory === null ? null : rtrim($this->directory, '/') . '/' . $this->className . '.php';
    }

    /**
     * Include the fresh dump of this key and return the instance it returns,
     * or null when there is none, it is stale, it is a symbolic link, or its
     * class is already declared in this process.
     */
    public function load(): ?ContainerInterface
    {
        $directory = $this->checkedDirectory();

        if ($directory === null) {
            return null;
        }

        $path = $this->fileIn($directory);

        if (!is_file($path) || is_link($path)) {
            return null;
        }

        if (!(new ConfigCache($path, $this->debug))->isFresh()) {
            return null;
        }

        // A class already declared in this process cannot be declared again:
        // the dump returns its instance only on its first include, and a
        // second boot of the same key in one process compiles instead.
        if (class_exists($this->className, false)) {
            return null;
        }

        $container = include $path;

        return $container instanceof ContainerInterface ? $container : null;
    }

    /**
     * Write the dumped code with the `ABSPATH` guard right after the opening
     * tag and a closing `return` of an instance of the dumped class. `ConfigCache` writes a temporary file and renames it, so a
     * concurrent request never reads a half-written file.
     *
     * @param array<ResourceInterface> $resources the build's tracked resources (debug only)
     */
    public function write(string $php, array $resources): void
    {
        $directory = $this->preparedDirectory();

        if ($directory === null) {
            throw new RuntimeException('The container dump directory is missing or refused; call ensureDirectory() first.');
        }

        $path = $this->fileIn($directory);

        if (!str_starts_with($php, '<?php')) {
            throw new InvalidArgumentException('The dumped container must start with the PHP opening tag.');
        }

        $guarded = "<?php\n\n" . self::ABSPATH_GUARD . "\n" . substr($php, \strlen('<?php'))
            . "\nreturn new \\" . $this->className . "();\n";

        $umask = umask(0o027);

        try {
            (new ConfigCache($path, $this->debug))->write($guarded, $this->debug ? $resources : null);
        } finally {
            umask($umask);
        }

        foreach ([$path, $path . '.meta', $path . '.meta.json'] as $file) {
            if (is_file($file)) {
                chmod($file, self::FILE_MODE);
            }
        }
    }

    /**
     * Create the directory (`0750`) and its three deny files (`0640`). False
     * when there is no directory, or it is a symbolic link, writable by
     * others, configured with a `..` segment, under an ancestor others can
     * write without the sticky bit or another user than the PHP process and
     * root owns,
     * inside a plugins directory or a system temporary directory, owned by
     * another user than the PHP process, or cannot be created. The default
     * directory and the product's override are held to the same rules, on
     * the configured path and on the path it resolves to.
     */
    public function ensureDirectory(): bool
    {
        return $this->preparedDirectory() !== null;
    }

    /**
     * Remove the dump files of every other key of this component. The dumps
     * of another product in the same directory stay.
     */
    public function prune(): void
    {
        $own = $this->className . '.php';

        foreach ($this->componentFiles() as $file) {
            $name = basename($file);

            if ($name !== $own && !str_starts_with($name, $own . '.')) {
                @unlink($file);
            }
        }
    }

    /**
     * Remove every dump file of this component; the directory, its deny
     * files and the dumps of another product in it stay.
     */
    public function clear(): void
    {
        foreach ($this->componentFiles() as $file) {
            @unlink($file);
        }
    }

    /**
     * Remove the dumps of this component and, when no other product's dump
     * remains, the directory and its deny files.
     */
    public function remove(): void
    {
        if ($this->directory === null || !is_dir($this->directory) || is_link($this->directory)) {
            return;
        }

        $this->clear();

        if ($this->dumpFiles() !== []) {
            return;
        }

        foreach (['index.php', '.htaccess', 'web.config'] as $name) {
            $file = rtrim($this->directory, '/') . '/' . $name;

            if (is_file($file) || is_link($file)) {
                @unlink($file);
            }
        }

        @rmdir($this->directory);
    }

    /**
     * Create the directory and its deny files and return the resolved path
     * that passed every check, or null when it is refused.
     */
    private function preparedDirectory(): ?string
    {
        if ($this->directory === null || $this->directory === '' || $this->hasParentSegment($this->directory)) {
            return null;
        }

        $directory = rtrim($this->directory, '/');
        $roots = self::pluginRoots();
        $basePath = $this->component->basePath();

        if ($basePath !== null && $basePath !== '') {
            $roots[] = $basePath;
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

        $real = $this->checkedDirectory();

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
     * The resolved path of the directory when it exists, is a real
     * directory, is not writable by others, sits under no ancestor others
     * can write without the sticky bit and under no system temporary
     * directory (both checked on the configured path and on the resolved
     * one), and is owned by the user the PHP process runs as (when the posix
     * functions can tell); null otherwise. The dump is read and written
     * through this path only.
     */
    private function checkedDirectory(): ?string
    {
        $directory = $this->directory === null ? '' : rtrim($this->directory, '/');

        if ($directory === '' || $this->hasParentSegment($directory) || is_link($directory) || !is_dir($directory)) {
            return null;
        }

        $real = realpath($directory);

        if ($real === false || !is_dir($real) || is_link($real)) {
            return null;
        }

        $perms = fileperms($real);

        if ($perms === false || ($perms & 0o002) !== 0) {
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

    private function fileIn(string $directory): string
    {
        return $directory . '/' . $this->className . '.php';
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

            if (!in_array($owner, [null, 0, $user], true)) {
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
     * Every dump file of the directory, of any product.
     *
     * @return list<string>
     */
    private function dumpFiles(): array
    {
        if ($this->directory === null || !is_dir($this->directory) || is_link($this->directory)) {
            return [];
        }

        $base = rtrim($this->directory, '/') . '/' . self::CLASS_PREFIX;

        return array_values(array_filter(
            [...(glob($base . '*.php') ?: []), ...(glob($base . '*.php.meta') ?: []), ...(glob($base . '*.php.meta.json') ?: [])],
            is_file(...),
        ));
    }

    /**
     * The dump files of this component, any key: the whole name is matched,
     * so a component whose name extends this one's (`shop` and `shop_pro`)
     * or maps to the same class-name part (`shop-pro` and `shop_pro`) never
     * matches. A file named before the tag
     * (`MiddagWpContainer_<component>_<key>`) matches too, so the first cold
     * build after an update prunes it.
     *
     * @return list<string>
     */
    private function componentFiles(): array
    {
        $legacy = self::CLASS_PREFIX . $this->componentPart() . '_';
        $pattern = '/^(?:' . preg_quote($this->componentPrefix(), '/') . '|' . preg_quote($legacy, '/') . ')[0-9a-f]{16}\.php(?:\.meta(?:\.json)?)?$/D';

        return array_values(array_filter($this->dumpFiles(), static fn (string $file): bool => preg_match($pattern, basename($file)) === 1));
    }

    /**
     * `MiddagWpContainer_<component>_<tag>_`: the component name as a class
     * name part, then the first 8 hex characters of its SHA-256, which tell
     * apart two names with one class name part.
     */
    private function componentPrefix(): string
    {
        return self::CLASS_PREFIX . $this->componentPart() . '_' . substr(hash('sha256', $this->component->componentName()), 0, 8) . '_';
    }

    private function componentPart(): string
    {
        return (string) preg_replace('/[^A-Za-z0-9_]/', '_', $this->component->componentName());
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
     * The real path of the path, or of its nearest existing ancestor followed by the rest.
     */
    private function nearestReal(string $path): string
    {
        $rest = '';

        while (!in_array($path, ['', '/', '.'], true)) {
            $real = realpath($path);

            if ($real !== false) {
                return $real . $rest;
            }

            $rest = '/' . basename($path) . $rest;
            $path = \dirname($path);
        }

        return $path . $rest;
    }

    /**
     * Whether the path has a `..` segment: `mkdir()` would create the
     * directories before it, wherever they are, before any check could
     * refuse the resolved place.
     */
    private function hasParentSegment(string $path): bool
    {
        return \in_array('..', preg_split('#[/\\\]#', $path) ?: [], true);
    }

    /**
     * @param list<string> $roots
     */
    private static function isUnder(string $path, array $roots): bool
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
}
