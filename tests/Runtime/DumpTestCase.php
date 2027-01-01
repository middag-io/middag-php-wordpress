<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Runtime;

use FilesystemIterator;
use Middag\WordPress\Runtime\WpDumpDirectoryProbe;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Tests\Runtime\Fixture\DumpKernel;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * A fresh dump directory per test, set as the plugin's container
 * directory. It lives under the directory named by the environment variable
 * `MIDDAG_TEST_DUMP_BASE` when set (an absolute path under no system
 * temporary directory), else under the repository's gitignored `.cache/`,
 * or, when the repository itself is checked out under a system temporary
 * directory (which the dump refuses), under
 * `$HOME/.cache/middag-wordpress-tests`, so the suite passes wherever it is
 * checked out. tearDown() removes the test's directory and then that
 * fallback base when it is empty, so a run leaves nothing in `$HOME`.
 *
 * @internal
 */
abstract class DumpTestCase extends TestCase
{
    public const string BASE_VARIABLE = 'MIDDAG_TEST_DUMP_BASE';

    protected string $root;

    protected string $directory;

    private false|string $originalLog = false;

    protected function setUp(): void
    {
        // Not a web request, unless the test says so.
        unset($_SERVER['REQUEST_METHOD']);
        WpKernel::resetAll();
        $GLOBALS['__wp_test_actions'] = [];
        $this->root = self::base() . '/middag-dump-' . bin2hex(random_bytes(6));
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
        self::releaseBase();
    }

    /**
     * The base of every dump directory a test makes: `MIDDAG_TEST_DUMP_BASE`
     * when set, else the first of the repository's `.cache/` and
     * `$HOME/.cache/middag-wordpress-tests` that is under no system temporary
     * directory.
     */
    public static function base(): string
    {
        $override = getenv(self::BASE_VARIABLE);

        if (\is_string($override) && $override !== '') {
            if (!str_starts_with($override, '/') || self::underTemporary($override)) {
                self::fail(self::BASE_VARIABLE . ' must be an absolute path under no system temporary directory.');
            }

            return rtrim($override, '/');
        }

        foreach (self::candidates() as $candidate) {
            if (!self::underTemporary($candidate)) {
                return $candidate;
            }
        }

        self::fail('No dump test directory outside the system temporary directories: set ' . self::BASE_VARIABLE . ' or HOME to one.');
    }

    /**
     * Remove the `$HOME/.cache/middag-wordpress-tests` base when it is the
     * one in use and holds nothing more; the repository's `.cache/` and a
     * directory named by `MIDDAG_TEST_DUMP_BASE` belong to their owner and
     * stay.
     */
    public static function releaseBase(): void
    {
        $base = self::base();
        $candidates = self::candidates();

        if (\count($candidates) === 2 && $base === $candidates[1] && is_dir($base) && !is_link($base)) {
            @rmdir($base);
        }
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

    /**
     * @return list<string> the repository's `.cache/`, then the `$HOME` fallback when HOME is set
     */
    private static function candidates(): array
    {
        $home = getenv('HOME');
        $candidates = [\dirname(__DIR__, 2) . '/.cache'];

        if (\is_string($home) && $home !== '') {
            $candidates[] = rtrim($home, '/') . '/.cache/middag-wordpress-tests';
        }

        return $candidates;
    }

    private static function underTemporary(string $path): bool
    {
        $real = $path;

        while (!file_exists($real) && \dirname($real) !== $real) {
            $real = \dirname($real);
        }

        $real = (string) realpath($real);

        foreach ((new WpDumpDirectoryProbe())->temporaryDirectories() as $temporary) {
            foreach (array_unique([rtrim($temporary, '/'), rtrim((string) realpath($temporary), '/')]) as $form) {
                if ($form !== '' && ($real === $form || str_starts_with($real, $form . '/') || str_starts_with($path, $form . '/'))) {
                    return true;
                }
            }
        }

        return false;
    }
}
