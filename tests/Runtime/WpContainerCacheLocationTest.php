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

use Middag\WordPress\Runtime\WpComponentContext;
use Middag\WordPress\Runtime\WpContainerCache;
use Middag\WordPress\Runtime\WpContainerCacheNotice;
use Middag\WordPress\Runtime\WpDumpDirectoryProbe;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Tests\Runtime\Fixture\DumpKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * WP-011, "Compiled container and its dump", location: under uploads by
 * default, overridable, never in the plugin or the temporary directory, and
 * in memory with a notice without a usable directory.
 *
 * @internal
 */
#[CoversClass(WpContainerCache::class)]
#[CoversClass(WpContainerCacheNotice::class)]
#[CoversClass(WpDumpDirectoryProbe::class)]
#[CoversClass(WpKernel::class)]
final class WpContainerCacheLocationTest extends DumpTestCase
{
    private string $uploads;

    protected function setUp(): void
    {
        parent::setUp();
        // Outside the system temporary directory, which the default refuses.
        $this->uploads = \dirname(__DIR__, 2) . '/.cache/uploads-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        self::removeTree($this->uploads);
        unset($GLOBALS['__wp_test_caps']);
        parent::tearDown();
    }

    #[Test]
    public function defaultsUnderUploads(): void
    {
        mkdir($this->uploads, 0o750, true);
        $GLOBALS['__wp_test_upload_dir'] = ['basedir' => $this->uploads, 'baseurl' => 'http://example.test/uploads'];
        DumpKernel::$directory = null;

        self::assertSame($this->uploads . '/middaglib-cache/fixture/container', WpContainerCache::defaultDirectory('fixture'));

        DumpKernel::init();

        self::assertCount(1, glob($this->uploads . '/middaglib-cache/fixture/container/MiddagWpContainer_dumped_*.php') ?: []);
    }

    #[Test]
    public function aConstantOverridesTheDirectory(): void
    {
        mkdir($this->uploads, 0o750, true);
        $GLOBALS['__wp_test_upload_dir'] = ['basedir' => $this->uploads, 'baseurl' => 'http://example.test/uploads'];

        DumpKernel::init();

        self::assertCount(1, $this->dumpFiles());
        self::assertDirectoryDoesNotExist($this->uploads . '/middaglib-cache');
    }

    #[Test]
    public function neverUnderThePluginOrTemporaryDirectory(): void
    {
        $temporary = sys_get_temp_dir() . '/middag-uploads-' . bin2hex(random_bytes(6));
        mkdir($temporary, 0o750, true);

        try {
            $GLOBALS['__wp_test_upload_dir'] = ['basedir' => $temporary, 'baseurl' => 'http://example.test/uploads'];
            self::assertNull(WpContainerCache::defaultDirectory('fixture'));
        } finally {
            rmdir($temporary);
        }

        $GLOBALS['__wp_test_upload_dir'] = ['basedir' => $this->uploads . '/missing', 'baseurl' => 'http://example.test/uploads'];
        self::assertNull(WpContainerCache::defaultDirectory('fixture'));

        $GLOBALS['__wp_test_upload_dir'] = ['basedir' => $this->uploads, 'baseurl' => '', 'error' => 'Unable to create directory.'];
        mkdir($this->uploads, 0o750, true);
        self::assertNull(WpContainerCache::defaultDirectory('fixture'));

        $plugin = $this->root . '/plugins/orders';
        mkdir($plugin, 0o750, true);
        $cache = new WpContainerCache(new WpComponentContext('orders', '1.0.0', $plugin), $plugin . '/cache/container', str_repeat('a', 16), false);
        self::assertFalse($cache->ensureDirectory());
        self::assertDirectoryDoesNotExist($plugin . '/cache');
    }

    #[Test]
    public function noWritableDirectoryCompilesInMemoryWithANotice(): void
    {
        DumpKernel::$directory = null;
        $GLOBALS['__wp_test_upload_dir'] = ['basedir' => $this->uploads . '/missing', 'baseurl' => 'http://example.test/uploads'];

        DumpKernel::init();

        self::assertInstanceOf(ContainerBuilder::class, DumpKernel::container());
        // One warning for the in-memory compile; the library version guard may
        // add its own once per site, depending on what ran before.
        self::assertSame(1, substr_count($this->log(), 'compiles its container on every request'));
        self::assertStringContainsString(DumpKernel::class, $this->log());

        self::assertSame('', $this->renderNotices());
        $GLOBALS['__wp_test_caps'] = ['activate_plugins' => true];
        $html = $this->renderNotices();
        self::assertStringContainsString('&quot;dumped&quot;', $html);
        self::assertStringContainsString('containerDirectory', $html);
        self::assertStringNotContainsString($this->uploads, $html);
        self::assertStringNotContainsString(\dirname(DumpKernel::PLUGIN_FILE), $html);
    }

    #[Test]
    public function anOverrideUnderTheTemporaryDirectoryIsRefused(): void
    {
        $temporary = sys_get_temp_dir() . '/middag-override-' . bin2hex(random_bytes(6));
        DumpKernel::$directory = $temporary . '/container';

        try {
            DumpKernel::init();

            self::assertInstanceOf(ContainerBuilder::class, DumpKernel::container());
            self::assertDirectoryDoesNotExist($temporary);
            self::assertSame(1, substr_count($this->log(), 'compiles its container on every request'));
            self::assertNotSame([], $GLOBALS['__wp_test_actions']['admin_notices'] ?? []);
        } finally {
            self::removeTree($temporary);
        }

        // The rule holds for any directory the probe names as temporary.
        $cache = $this->cache($this->directory, new WpDumpDirectoryProbe(temporaryDirectories: fn (): array => [$this->root]));
        self::assertFalse($cache->ensureDirectory());
        self::assertDirectoryDoesNotExist($this->directory);
    }

    private function cache(string $directory, ?WpDumpDirectoryProbe $probe = null): WpContainerCache
    {
        return new WpContainerCache(new WpComponentContext('dumped', '1.0.0', \dirname(DumpKernel::PLUGIN_FILE)), $directory, str_repeat('a', 16), false, $probe);
    }

    private function renderNotices(): string
    {
        ob_start();

        foreach ($GLOBALS['__wp_test_actions']['admin_notices'] ?? [] as $registered) {
            ($registered['callback'])();
        }

        return (string) ob_get_clean();
    }
}
