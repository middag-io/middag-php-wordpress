<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Runtime\Composition;

use Middag\WordPress\Admin\AdminRouteRegistrar;
use Middag\WordPress\Http\Routing\PublicRouteRegistrar;
use Middag\WordPress\Http\WpRestKernel;
use Middag\WordPress\Runtime\WpBootstrap;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Security\WpCallbackGate;
use Middag\WordPress\Settings\SettingsPageRegistrar;
use Middag\WordPress\Tests\Fixture\Orders\Widget;
use Middag\WordPress\Tests\Runtime\DumpTestCase;
use Middag\WordPress\Tests\Runtime\Fixture\DumpKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * WP-011, the container dump: a warm boot loads the dumped class and never
 * runs the build, so `WpBootstrap::configure()` and the plugin's `services()`
 * run once per dump; the warm container resolves the same services as the
 * cold one. Each test runs in its own process: the dumped class, once
 * declared, stays declared for the rest of a process.
 *
 * @internal
 */
#[CoversClass(WpKernel::class)]
#[CoversClass(WpBootstrap::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class WarmBootParityTest extends DumpTestCase
{
    /** Library host entries and the plugin's own `Widget`. */
    private const array ENTRIES = [LoggerInterface::class, WpKernel::class, Widget::class, AdminRouteRegistrar::class, PublicRouteRegistrar::class, WpRestKernel::class, WpCallbackGate::class, SettingsPageRegistrar::class];

    private int $builds = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->builds = 0;
        DumpKernel::$change = function (ContainerBuilder $builder): void {
            // services() runs inside the build, right after configure().
            ++$this->builds;
        };
    }

    protected function tearDown(): void
    {
        DumpKernel::$change = null;
        parent::tearDown();
    }

    #[Test]
    public function aWarmBootNeverCallsConfigure(): void
    {
        DumpKernel::init();
        self::assertSame(1, $this->builds, 'the cold boot builds');
        self::assertInstanceOf(ContainerBuilder::class, DumpKernel::container());

        WpKernel::resetAll();
        DumpKernel::init();

        self::assertSame(1, $this->builds, 'the warm boot loads the dump and builds nothing');
        self::assertNotInstanceOf(ContainerBuilder::class, DumpKernel::container());
    }

    #[Test]
    public function coldAndWarmResolveTheSameServices(): void
    {
        DumpKernel::init();
        $cold = $this->resolved();

        WpKernel::resetAll();
        DumpKernel::init();
        self::assertNotInstanceOf(ContainerBuilder::class, DumpKernel::container());

        self::assertSame($cold, $this->resolved());
    }

    /**
     * The class each host entry resolves to.
     *
     * @return array<string, class-string>
     */
    private function resolved(): array
    {
        $classes = [];

        foreach (self::ENTRIES as $id) {
            $classes[$id] = DumpKernel::get($id)::class;
        }

        ksort($classes);

        return $classes;
    }
}
