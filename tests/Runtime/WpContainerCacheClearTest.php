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

use Middag\WordPress\Runtime\WpContainerCache;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Tests\Runtime\Fixture\DumpKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;

/**
 * WP-011, "Compiled container and its dump", clearing: a cold build prunes
 * the other keys, `deactivate()` clears and `uninstall()` removes.
 *
 * @internal
 */
#[CoversClass(WpContainerCache::class)]
#[CoversClass(WpKernel::class)]
final class WpContainerCacheClearTest extends DumpTestCase
{
    protected function setUp(): void
    {
        require_once __DIR__ . '/../stubs/wp-schema-stubs.php';

        parent::setUp();
    }

    #[Test]
    public function aColdBuildPrunesTheOtherKeys(): void
    {
        mkdir($this->directory, 0o750, true);
        $stale = $this->directory . '/MiddagWpContainer_dumped_0123456789abcdef.php';
        file_put_contents($stale, '<?php');
        file_put_contents($stale . '.meta', '');
        $other = $this->directory . '/MiddagWpContainer_other_0123456789abcdef.php';
        file_put_contents($other, '<?php');

        DumpKernel::init();

        self::assertFileDoesNotExist($stale);
        self::assertFileDoesNotExist($stale . '.meta');
        self::assertFileExists($other);
        self::assertCount(1, glob($this->directory . '/MiddagWpContainer_dumped_*.php') ?: []);
    }

    #[Test]
    public function deactivateClearsTheDumpAndKeepsTheDenyFiles(): void
    {
        DumpKernel::init();
        DumpKernel::deactivate();

        self::assertSame([], $this->dumpFiles());
        self::assertFileExists($this->directory . '/.htaccess');
        self::assertFileExists($this->directory . '/index.php');
    }

    #[Test]
    public function uninstallRemovesTheDirectory(): void
    {
        DumpKernel::init();
        DumpKernel::uninstall();

        self::assertDirectoryDoesNotExist($this->directory);
    }
}
