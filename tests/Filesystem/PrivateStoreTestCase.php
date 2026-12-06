<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Filesystem;

use Middag\WordPress\Tests\Runtime\DumpTestCase;
use PHPUnit\Framework\TestCase;

/**
 * A fresh root for a protected store test, under the dump test base (never a
 * system temporary directory, which the store refuses).
 *
 * @internal
 */
abstract class PrivateStoreTestCase extends TestCase
{
    protected string $root;

    protected function setUp(): void
    {
        $base = DumpTestCase::base();
        @mkdir($base, 0o750, true);
        $this->root = $base . '/middag-store-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0o750);
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__wp_test_upload_dir']);
        self::removeTree($this->root);
        DumpTestCase::releaseBase();
    }

    protected static function removeTree(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            @unlink($path);

            return;
        }

        if (!is_dir($path)) {
            return;
        }

        @chmod($path, 0o750);

        foreach (scandir($path) ?: [] as $name) {
            if ($name !== '.' && $name !== '..') {
                self::removeTree($path . '/' . $name);
            }
        }

        @rmdir($path);
    }
}
