<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Runtime;

use FilesystemIterator;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Tests\Runtime\Fixture\DumpKernel;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * A fresh dump directory per test, under the repository's gitignored
 * `.cache/` (the dump refuses the system temporary directory), set as the
 * product's container directory.
 *
 * @internal
 */
abstract class DumpTestCase extends TestCase
{
    protected string $root;

    protected string $directory;

    private false|string $originalLog = false;

    protected function setUp(): void
    {
        WpKernel::resetAll();
        $GLOBALS['__wp_test_actions'] = [];
        $this->root = \dirname(__DIR__, 2) . '/.cache/middag-dump-' . bin2hex(random_bytes(6));
        @mkdir(\dirname($this->root), 0o750, true);
        $this->directory = $this->root . '/container';
        DumpKernel::$directory = $this->directory;
        $this->originalLog = ini_set('error_log', $this->root . '.log');
    }

    protected function tearDown(): void
    {
        WpKernel::resetAll();
        DumpKernel::$directory = null;
        DumpKernel::$bearerTokenCheck = null;
        unset($GLOBALS['__wp_test_actions'], $GLOBALS['__wp_test_upload_dir'], $GLOBALS['__wp_test_salt']);
        ini_set('error_log', (string) $this->originalLog);
        @unlink($this->root . '.log');
        self::removeTree($this->root);
    }

    /**
     * @return list<string> the dump files of the directory
     */
    protected function dumpFiles(): array
    {
        return glob($this->directory . '/MiddagWpContainer_*.php') ?: [];
    }

    protected function log(): string
    {
        return is_file($this->root . '.log') ? (string) file_get_contents($this->root . '.log') : '';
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
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);

        foreach ($iterator as $file) {
            if ($file->isDir() && !$file->isLink()) {
                @rmdir($file->getPathname());
            } else {
                @unlink($file->getPathname());
            }
        }

        @rmdir($path);
    }
}
