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

use Middag\Framework\Kernel\Container\HostVisibilityPass;
use Middag\WordPress\Runtime\Contract\PluginUninstallInterface;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Tests\Runtime\Fixture\DumpKernel;
use Middag\WordPress\Tests\Runtime\Fixture\FaultyKernel;
use Middag\WordPress\Tests\Runtime\Fixture\RecordingUninstall;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * WP-011, lifecycle: `uninstall()` runs the container-free cleanup and the
 * plugin's `onUninstall()`, then boots and runs the plugin's
 * `PluginUninstallInterface` entry when it registered one. A failed boot or a
 * throwing entry is logged and the uninstall returns, so WordPress still
 * deletes the plugin's files.
 *
 * @internal
 */
#[CoversClass(WpKernel::class)]
final class FixturePluginLifecycleTest extends DumpTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        RecordingUninstall::$runs = 0;
        RecordingUninstall::$fail = false;
        $GLOBALS['__wp_test_options'] = ['dumped_rewrite_fingerprint' => 'abc'];
    }

    protected function tearDown(): void
    {
        DumpKernel::$change = null;
        FaultyKernel::$failAt = FaultyKernel::WIRE;
        RecordingUninstall::$runs = 0;
        RecordingUninstall::$fail = false;
        unset($GLOBALS['__wp_test_options']);
        parent::tearDown();
    }

    #[Test]
    public function uninstallBootsAndRemovesEverything(): void
    {
        $this->registerTheEntry();

        DumpKernel::uninstall();

        self::assertArrayNotHasKey('dumped_rewrite_fingerprint', $GLOBALS['__wp_test_options'], 'the container-free cleanup ran');
        self::assertSame(1, RecordingUninstall::$runs, "the plugin's entry ran after the boot");
        self::assertSame([], $this->dumpFiles(), 'the dump directory is removed');
    }

    #[Test]
    public function aPluginWithoutAnEntryUninstallsQuietly(): void
    {
        DumpKernel::uninstall();

        self::assertArrayNotHasKey('dumped_rewrite_fingerprint', $GLOBALS['__wp_test_options']);
        self::assertStringNotContainsString('uninstall', $this->log());
    }

    #[Test]
    public function aThrowingEntryIsLoggedAndTheUninstallReturns(): void
    {
        $this->registerTheEntry();
        RecordingUninstall::$fail = true;

        DumpKernel::uninstall();

        self::assertSame(1, RecordingUninstall::$runs);
        self::assertStringContainsString('The uninstall entry of the plugin dumped failed', $this->log());
    }

    #[Test]
    public function aFailedBootIsLoggedAndTheUninstallReturns(): void
    {
        FaultyKernel::$failAt = FaultyKernel::BUILD;
        $GLOBALS['__wp_test_options'] = ['faulty_rewrite_fingerprint' => 'abc'];

        FaultyKernel::uninstall();

        self::assertArrayNotHasKey('faulty_rewrite_fingerprint', $GLOBALS['__wp_test_options'], 'the container-free cleanup ran first');
        self::assertStringContainsString('The plugin faulty did not boot on uninstall; its uninstall entry did not run', $this->log());
    }

    private function registerTheEntry(): void
    {
        DumpKernel::$change = static function (ContainerBuilder $builder): void {
            $builder->register(PluginUninstallInterface::class, RecordingUninstall::class)->addTag(HostVisibilityPass::HOST_ENTRY_TAG);
        };
    }
}
