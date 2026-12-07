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

use Middag\WordPress\Filesystem\WpPrivateFilesystem;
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
        // add_option(), which the default directory calls once per site.
        require_once __DIR__ . '/../stubs/wp-schema-stubs.php';
        unset($GLOBALS['__wp_test_options'][WpPrivateFilesystem::SEGMENT_OPTION], $GLOBALS['__wp_test_option_autoload'][WpPrivateFilesystem::SEGMENT_OPTION]);
        $base = DumpTestCase::base();
        @mkdir($base, 0o750, true);
        $this->root = $base . '/middag-store-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0o750);
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__wp_test_upload_dir'], $GLOBALS['__wp_test_options'][WpPrivateFilesystem::SEGMENT_OPTION], $GLOBALS['__wp_test_option_autoload'][WpPrivateFilesystem::SEGMENT_OPTION]);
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
