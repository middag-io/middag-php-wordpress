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
use Middag\WordPress\Tests\Runtime\Fixture\AcmeKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(WpKernel::class)]
final class KernelTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['__wp_test_actions'] = [];
        AcmeKernel::$wireCount = 0;
        WpKernel::resetAll();
    }

    protected function tearDown(): void
    {
        WpKernel::resetAll();
        unset($GLOBALS['__wp_test_actions']);
    }

    #[Test]
    public function initIsIdempotent(): void
    {
        AcmeKernel::init();
        $container = AcmeKernel::container();

        AcmeKernel::init();

        self::assertSame($container, AcmeKernel::container());
        self::assertSame(1, AcmeKernel::$wireCount);
        self::assertCount(1, $GLOBALS['__wp_test_actions']['init']);
    }

    #[Test]
    public function getBeforeBootThrowsKernelBootException(): void
    {
        $this->expectException(KernelBootException::class);
        $this->expectExceptionMessage(AcmeKernel::class . '::init()');

        AcmeKernel::get(AcmeKernel::MARKER);
    }
}
