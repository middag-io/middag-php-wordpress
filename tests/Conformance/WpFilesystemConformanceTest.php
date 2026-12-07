<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Conformance;

use Middag\Framework\Filesystem\Conformance\FilesystemConformanceTestCase;
use Middag\Framework\Filesystem\Contract\FilesystemInterface;
use Middag\WordPress\Filesystem\WpPrivateFilesystem;
use Middag\WordPress\Tests\Runtime\DumpTestCase;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * The framework filesystem kit (FW-024) over the protected store
 * (WP-006 row 8).
 *
 * @internal
 */
#[CoversClass(WpPrivateFilesystem::class)]
final class WpFilesystemConformanceTest extends FilesystemConformanceTestCase
{
    private string $root = '';

    protected function tearDown(): void
    {
        if ($this->root !== '') {
            self::removeTree($this->root);
            DumpTestCase::releaseBase();
        }
    }

    protected function createFilesystem(): FilesystemInterface
    {
        if ($this->root === '') {
            $base = DumpTestCase::base();
            @mkdir($base, 0o750, true);
            $this->root = $base . '/middag-store-kit-' . bin2hex(random_bytes(6));
        }

        return new WpPrivateFilesystem('acme', $this->root);
    }

    private static function removeTree(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            @unlink($path);

            return;
        }

        foreach (is_dir($path) ? scandir($path) ?: [] : [] as $name) {
            if ($name !== '.' && $name !== '..') {
                self::removeTree($path . '/' . $name);
            }
        }

        @rmdir($path);
    }
}
