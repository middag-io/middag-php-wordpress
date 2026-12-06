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

use LogicException;
use Middag\WordPress\Exception\KernelBootException;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Tests\Fixture\Billing\Invoice;
use Middag\WordPress\Tests\Fixture\Catalog\CatalogService;
use Middag\WordPress\Tests\Fixture\Orders\Widget;
use Middag\WordPress\Tests\Runtime\Fixture\BillingKernel;
use Middag\WordPress\Tests\Runtime\Fixture\BootRecorder;
use Middag\WordPress\Tests\Runtime\Fixture\CatalogKernel;
use Middag\WordPress\Tests\Runtime\Fixture\OrdersKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * WP-011, "Build order": the cold build runs its steps in the documented
 * order, and each module row reaches discovery with its own options.
 *
 * @internal
 */
#[CoversClass(WpKernel::class)]
final class BuildOrderTest extends TestCase
{
    protected function setUp(): void
    {
        WpKernel::resetAll();
        BootRecorder::reset();
        CatalogKernel::$sourceDirectory = 'classes';
        BillingKernel::$exclude = true;
    }

    protected function tearDown(): void
    {
        WpKernel::resetAll();
        BootRecorder::reset();
        CatalogKernel::$sourceDirectory = 'classes';
        BillingKernel::$exclude = true;
    }

    #[Test]
    public function theStepsRunInTheDocumentedOrder(): void
    {
        OrdersKernel::init();
        OrdersKernel::container();

        // When the product's definitions run (step 6): the bootstrap (2), the
        // messenger (3) and discovery (4) ran; the framework defaults (7) and
        // the framework passes (10) did not.
        self::assertTrue(BootRecorder::$atBuild['bootstrap']);
        self::assertTrue(BootRecorder::$atBuild['messenger']);
        self::assertTrue(BootRecorder::$atBuild['discovery']);
        self::assertFalse(BootRecorder::$atBuild['defaults']);
        self::assertFalse(BootRecorder::$atBuild['kernelPasses']);
    }

    #[Test]
    public function explicitDefinitionsWinOverDiscovery(): void
    {
        OrdersKernel::init();

        $widget = OrdersKernel::get(Widget::class);

        self::assertInstanceOf(Widget::class, $widget);
        self::assertSame('explicit', $widget->origin);
    }

    #[Test]
    public function kernelPassesRegisterLast(): void
    {
        OrdersKernel::init();

        // The host entry tagged at step 8, after the product's definitions, is
        // published by the visibility pass of step 10.
        self::assertInstanceOf(Widget::class, OrdersKernel::get(Widget::class));
        self::assertTrue(OrdersKernel::container()->has('http_kernel'));
    }

    #[Test]
    public function aRootWithoutSrcFails(): void
    {
        CatalogKernel::$sourceDirectory = null;
        CatalogKernel::init();

        try {
            CatalogKernel::container();
            self::fail('A module root without its source directory must fail the boot.');
        } catch (KernelBootException $kernelBootException) {
            $cause = $kernelBootException->getPrevious();
            self::assertInstanceOf(LogicException::class, $cause);
            self::assertStringContainsString('"src/"', $cause->getMessage());
        }
    }

    #[Test]
    public function anExcludeOfAModuleRowReachesDiscovery(): void
    {
        BillingKernel::init();
        self::assertInstanceOf(Invoice::class, BillingKernel::get(Invoice::class));

        WpKernel::resetAll();
        BillingKernel::$exclude = false;
        BillingKernel::init();

        $this->expectException(KernelBootException::class);
        BillingKernel::container();
    }

    #[Test]
    public function aSourceDirectoryOfAModuleRowIsDiscovered(): void
    {
        CatalogKernel::init();

        self::assertInstanceOf(CatalogService::class, CatalogKernel::get(CatalogService::class));
    }
}
