<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Database\Fixture;

use FilesystemIterator;
use LogicException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Copies of the library with the classes renamed, as the plugins that are
 * distributed carry it: `First\Middag\WordPress\...`, with a framework of its own.
 * `Older` has the database classes of 2.0.0-rc.26, kept in `rc26/`, and `Next`
 * keeps the transactions in a later format.
 *
 * @internal
 */
final class RenamedCopies
{
    private const array NAMES = ['First', 'Second', 'Older', 'Next'];

    private const string OLDER = __DIR__ . '/rc26/';

    /** Writes the copies in a new directory. */
    public static function write(): string
    {
        $target = sys_get_temp_dir() . '/middaglib-copies-' . bin2hex(random_bytes(6));

        foreach (self::NAMES as $name) {
            foreach (self::sources() as $part => $source) {
                foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS)) as $file) {
                    if (!$file instanceof SplFileInfo || $file->getExtension() !== 'php') {
                        continue;
                    }

                    $path = substr($file->getPathname(), \strlen($source));
                    $older = self::OLDER . basename($path) . '.txt';
                    $isOlder = $name === 'Older' && $part === 'wordpress' && \dirname($path) === '/Database' && is_file($older);
                    $copy = $target . '/' . $name . '/' . $part . $path;

                    if (!is_dir(\dirname($copy))) {
                        mkdir(\dirname($copy), 0o700, true);
                    }

                    $code = self::renamed((string) file_get_contents($isOlder ? $older : $file->getPathname()), $name);

                    if ($name === 'Next' && basename($path) === 'WpdbConnectionAdapter.php') {
                        $code = str_replace('STATE_VERSION = 2;', 'STATE_VERSION = 3;', $code, $changed);
                        if ($changed !== 1) {
                            throw new LogicException('The version of the state is not where the fixture looks for it.');
                        }
                    }

                    file_put_contents($copy, $code);
                }
            }
        }

        return $target;
    }

    /** Loads the classes of the copies in this process. */
    public static function load(string $target): void
    {
        spl_autoload_register(static function (string $class) use ($target): void {
            foreach (self::NAMES as $name) {
                foreach (['tests' => 'WordPress\Tests', 'wordpress' => 'WordPress', 'framework' => 'Framework'] as $part => $namespace) {
                    $prefix = $name . '\Middag\\' . $namespace . '\\';

                    if (str_starts_with($class, $prefix)) {
                        $file = $target . '/' . $name . '/' . $part . '/' . str_replace('\\', '/', substr($class, \strlen($prefix))) . '.php';

                        if (is_file($file)) {
                            require $file;
                        }

                        return;
                    }
                }
            }
        });
    }

    public static function remove(string $target): void
    {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($target, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $file) {
            if ($file instanceof SplFileInfo) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
        }

        rmdir($target);
    }

    /** @return array<string, string> */
    private static function sources(): array
    {
        $root = \dirname(__DIR__, 4);

        return ['wordpress' => $root . '/src', 'framework' => $root . '/vendor/middag-io/framework/src', 'tests/Integration/Database/Fixture' => __DIR__, 'tests/Runtime/Fixture' => $root . '/tests/Runtime/Fixture'];
    }

    private static function renamed(string $source, string $name): string
    {
        return (string) preg_replace('/(?<![A-Za-z0-9_])Middag(\\\{1,2})(?=WordPress|Framework)/', $name . '$1Middag$1', $source);
    }
}
