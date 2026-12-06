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
use Middag\WordPress\Tests\Fixture\Orders\Widget;
use Middag\WordPress\Tests\Runtime\Fixture\DumpKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * WP-011, "Compiled container and its dump", control a: the dump starts with
 * the `ABSPATH` guard, and a warm boot runs the dumped class.
 *
 * @internal
 */
#[CoversClass(WpContainerCache::class)]
#[CoversClass(WpKernel::class)]
final class ContainerDumpGuardTest extends DumpTestCase
{
    #[Test]
    public function theFileStartsWithTheAbspathGuard(): void
    {
        DumpKernel::init();

        $files = $this->dumpFiles();
        self::assertCount(1, $files);
        self::assertStringStartsWith("<?php\n\n" . WpContainerCache::ABSPATH_GUARD . "\n", (string) file_get_contents($files[0]));
    }

    #[Test]
    public function aWarmBootRunsTheDumpedClass(): void
    {
        DumpKernel::init();
        self::assertInstanceOf(ContainerBuilder::class, DumpKernel::container());

        WpKernel::resetAll();
        DumpKernel::init();

        $container = DumpKernel::container();
        self::assertNotInstanceOf(ContainerBuilder::class, $container);
        self::assertStringStartsWith('MiddagWpContainer_dumped_', $container::class);
        self::assertInstanceOf(Widget::class, DumpKernel::get(Widget::class));
        self::assertInstanceOf(DumpKernel::class, DumpKernel::get(WpKernel::class));
    }
}
