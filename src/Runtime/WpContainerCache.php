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
 * One file per key, named and classed after the component and the key, in a
 * directory that is never the plugin's nor the system temporary one. Five
 * controls hold: the file starts with the `ABSPATH` guard; the directory holds
 * three deny files (`index.php`, `.htaccess`, `web.config`) and the nginx rule
 * is documented; the dump holds no secret (`WpDumpParametersPass`);
 * directories are `0750`, files `0640`, and a directory is refused when it
 * is a symbolic link, writable by others, under an ancestor others can write
 * without the sticky bit, under a system temporary directory, or owned by
 * another user than the PHP process; the key is an HMAC under the site's
 * `wp_salt('auth')`.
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

        $this->className = self::CLASS_PREFIX . $this->componentPart($component->componentName()) . '_' . $key;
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
        $path = $this->path();

        if ($path === null || !$this->usable() || !is_file($path) || is_link($path)) {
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
        $path = $this->path();

        if ($path === null || !$this->ensureDirectory()) {
            throw new RuntimeException('The container dump directory is missing or refused; call ensureDirectory() first.');
        }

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
     * others, under an ancestor others can write without the sticky bit,
     * inside a plugins directory or a system temporary directory, owned by
     * another user than the PHP process, or cannot be created. The default
     * directory and the product's override are held to the same rules.
     */
    public function ensureDirectory(): bool
    {
        if ($this->directory === null || $this->directory === '') {
            return false;
        }

        $directory = rtrim($this->directory, '/');
        $roots = self::pluginRoots();
        $basePath = $this->component->basePath();

        if ($basePath !== null && $basePath !== '') {
            $roots[] = $basePath;
        }

        $nearest = $this->nearestReal($directory);

        if (self::isUnder($nearest, [...$roots, ...$this->probe->temporaryDirectories()]) || $this->underOpenAncestor($nearest)) {
            return false;
        }

        if (!is_dir($directory) && !is_link($directory)) {
            $umask = umask(0o027);

            try {
                if (!@mkdir($directory, self::DIRECTORY_MODE, true) && !is_dir($directory)) {
                    return false;
                }
            } finally {
                umask($umask);
            }
        }

        if (!$this->usable() || !is_writable($directory)) {
            return false;
        }

        foreach (['index.php' => "<?php\n", '.htaccess' => self::HTACCESS, 'web.config' => self::WEB_CONFIG] as $name => $content) {
            $file = $directory . '/' . $name;

            if (is_link($file)) {
                return false;
            }

            if (!is_file($file)) {
                if (file_put_contents($file, $content, LOCK_EX) === false) {
                    return false;
                }

                chmod($file, self::FILE_MODE);
            }
        }

        return true;
    }

    /**
     * Remove the dump files of every other key of this component.
     */
    public function prune(): void
    {
        $own = $this->className . '.php';

        foreach ($this->dumpFiles(self::CLASS_PREFIX . $this->componentPart($this->component->componentName()) . '_') as $file) {
            $name = basename($file);

            if (!str_starts_with($name, $own)) {
                @unlink($file);
            }
        }
    }

    /**
     * Remove every dump file; the directory and its deny files stay.
     */
    public function clear(): void
    {
        foreach ($this->dumpFiles(self::CLASS_PREFIX) as $file) {
            @unlink($file);
        }
    }

    /**
     * Remove the directory with everything the library wrote in it.
     */
    public function remove(): void
    {
        if ($this->directory === null || !is_dir($this->directory) || is_link($this->directory)) {
            return;
        }

        $this->clear();

        foreach (['index.php', '.htaccess', 'web.config'] as $name) {
            $file = rtrim($this->directory, '/') . '/' . $name;

            if (is_file($file) || is_link($file)) {
                @unlink($file);
            }
        }

        @rmdir($this->directory);
    }

    /**
     * The directory exists, is a real directory, is not writable by others,
     * sits under no ancestor others can write without the sticky bit and
     * under no system temporary directory, and is owned by the user the PHP
     * process runs as (when the posix functions can tell).
     */
    private function usable(): bool
    {
        $directory = $this->directory === null ? '' : rtrim($this->directory, '/');

        if ($directory === '' || is_link($directory) || !is_dir($directory)) {
            return false;
        }

        $perms = fileperms($directory);
        $real = realpath($directory);

        if ($perms === false || ($perms & 0o002) !== 0 || $real === false) {
            return false;
        }

        if (self::isUnder($real, $this->probe->temporaryDirectories()) || $this->underOpenAncestor($real)) {
            return false;
        }

        $user = $this->probe->processUser();

        return $user === null || $this->probe->ownerOf($real) === $user;
    }

    /**
     * Whether an ancestor of the path is writable by others without the
     * sticky bit: another local user could rename the directory away and put
     * their own in its place.
     */
    private function underOpenAncestor(string $path): bool
    {
        $parent = \dirname($path);

        while (true) {
            $perms = @fileperms($parent);

            if ($perms !== false && ($perms & 0o002) !== 0 && ($perms & 0o1000) === 0) {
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
     * @return list<string>
     */
    private function dumpFiles(string $prefix): array
    {
        if ($this->directory === null || !is_dir($this->directory) || is_link($this->directory)) {
            return [];
        }

        $base = rtrim($this->directory, '/') . '/' . $prefix;

        return array_values(array_filter(
            [...(glob($base . '*.php') ?: []), ...(glob($base . '*.php.meta') ?: []), ...(glob($base . '*.php.meta.json') ?: [])],
            is_file(...),
        ));
    }

    private function componentPart(string $componentName): string
    {
        return (string) preg_replace('/[^A-Za-z0-9_]/', '_', $componentName);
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
     * @param list<string> $roots
     */
    private static function isUnder(string $path, array $roots): bool
    {
        foreach ($roots as $root) {
            $real = realpath($root);
            $root = rtrim($real === false ? $root : $real, '/');

            if ($root !== '' && ($path === $root || str_starts_with($path, $root . '/'))) {
                return true;
            }
        }

        return false;
    }
}
