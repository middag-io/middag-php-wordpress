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

use Middag\Framework\Kernel\ContainerFactory;
use ReflectionClass;
use Throwable;

/**
 * The library fingerprint of the container dump key (WP-011, "Compiled
 * container and its dump"): the real directories of the loaded copies of
 * {@see WpKernel} and of the framework's `ContainerFactory`, plus the
 * `version` and `reference` that the product's `installed.php` records for
 * every `middag-io/*` package and for `symfony/dependency-injection`.
 *
 * @internal
 */
final readonly class WpLibraryFingerprint
{
    private const string DI_PACKAGE = 'symfony/dependency-injection';

    /**
     * @param string $vendorDirectory the product's own vendor directory, the one the version guard reads
     *
     * @return null|string null when the product's set cannot be read: the kernel then does not dump
     */
    public static function of(string $vendorDirectory): ?string
    {
        $versions = self::versions($vendorDirectory);

        if ($versions === null) {
            return null;
        }

        return self::fromParts([self::directoryOf(WpKernel::class), self::directoryOf(ContainerFactory::class)], $versions);
    }

    /**
     * The fingerprint of the loaded copies' directories and of a Composer
     * `versions` map: only the `middag-io/*` packages and
     * `symfony/dependency-injection` count, by `version` and `reference`.
     *
     * @param list<string> $directories
     * @param array<mixed> $versions
     */
    public static function fromParts(array $directories, array $versions): string
    {
        $parts = $directories;

        ksort($versions);

        foreach ($versions as $package => $entry) {
            if (!\is_string($package) || !\is_array($entry)) {
                continue;
            }

            if (!str_starts_with($package, 'middag-io/') && $package !== self::DI_PACKAGE) {
                continue;
            }

            $parts[] = $package . '@' . self::field($entry, 'version') . '#' . self::field($entry, 'reference');
        }

        return hash('sha256', implode("\n", $parts));
    }

    /**
     * @return null|array<mixed>
     */
    private static function versions(string $vendorDirectory): ?array
    {
        $file = rtrim($vendorDirectory, '/') . '/composer/installed.php';

        try {
            if (!is_file($file) || !is_readable($file)) {
                return null;
            }

            $data = include $file;
        } catch (Throwable) {
            return null;
        }

        if (!\is_array($data) || !\is_array($data['versions'] ?? null)) {
            return null;
        }

        return $data['versions'];
    }

    /**
     * @param class-string $class
     */
    private static function directoryOf(string $class): string
    {
        $file = (string) (new ReflectionClass($class))->getFileName();
        $directory = realpath(\dirname($file));

        return $directory === false ? \dirname($file) : $directory;
    }

    /**
     * @param array<mixed> $entry
     */
    private static function field(array $entry, string $name): string
    {
        $value = $entry[$name] ?? '';

        return \is_string($value) ? $value : '';
    }
}
