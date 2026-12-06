<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Hook;

use Middag\WordPress\Runtime\WpHookRegisters;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Tests\Runtime\Fixture\BootRecorder;
use Middag\WordPress\Tests\Runtime\Fixture\OrdersKernel;
use Middag\WordPress\Tests\Runtime\Fixture\StrayHooks;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * WP-011, "Events and hooks": boot step 6 registers every discovered
 * `HookRegisterInterface` class and nothing else.
 *
 * @internal
 */
#[CoversClass(WpHookRegisters::class)]
final class HookDiscoveryTest extends TestCase
{
    protected function setUp(): void
    {
        WpKernel::resetAll();
        BootRecorder::reset();
    }

    protected function tearDown(): void
    {
        WpKernel::resetAll();
        BootRecorder::reset();
    }

    #[Test]
    public function everyDiscoveredHookClassIsRegistered(): void
    {
        OrdersKernel::init();

        self::assertSame(['build', 'hooks', 'wire'], BootRecorder::$events);
    }

    #[Test]
    public function aClassOutsideTheDiscoveredResourcesIsNotRegistered(): void
    {
        self::assertTrue(class_exists(StrayHooks::class));

        OrdersKernel::init();
        OrdersKernel::container();

        self::assertNotContains('stray-hooks', BootRecorder::$events);
    }
}
