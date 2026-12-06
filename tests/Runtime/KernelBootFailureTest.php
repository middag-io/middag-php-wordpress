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

use Middag\WordPress\Exception\KernelBootException;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Tests\Runtime\Fixture\BrokenWireKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * @internal
 */
#[CoversClass(WpKernel::class)]
final class KernelBootFailureTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['__wp_test_actions'] = [];
        $GLOBALS['__wp_test_shortcodes'] = [];
        BrokenWireKernel::$wireCount = 0;
        WpKernel::resetAll();
    }

    protected function tearDown(): void
    {
        WpKernel::resetAll();
        unset($GLOBALS['__wp_test_actions'], $GLOBALS['__wp_test_shortcodes']);
    }

    #[Test]
    public function wireHooksAreRemoved(): void
    {
        BrokenWireKernel::init();

        self::assertSame([], $GLOBALS['__wp_test_actions']['init'] ?? []);
        self::assertArrayNotHasKey('broken_tag', $GLOBALS['__wp_test_shortcodes']);
    }

    #[Test]
    public function aFailedBootIsTriedOncePerProcess(): void
    {
        BrokenWireKernel::init();
        BrokenWireKernel::init();

        self::assertSame(1, BrokenWireKernel::$wireCount);

        try {
            BrokenWireKernel::container();
            self::fail('A failed boot must leave no container.');
        } catch (KernelBootException $kernelBootException) {
            self::assertSame(BrokenWireKernel::class, $kernelBootException->kernelClass);
            self::assertInstanceOf(RuntimeException::class, $kernelBootException->getPrevious());
            self::assertSame('wire failed', $kernelBootException->getPrevious()->getMessage());
        }
    }
}
