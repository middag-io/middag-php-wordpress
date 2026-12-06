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

use Middag\Framework\Database\Contract\ConnectionAdapterInterface;
use Middag\Framework\Kernel\Container\HostVisibilityPass;
use Middag\Framework\Kernel\Contract\ConfigResolverInterface;
use Middag\WordPress\Database\WpTableNames;
use Middag\WordPress\Runtime\WpHookRegisters;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Tests\Fixture\Orders\OrderService;
use Middag\WordPress\Tests\Fixture\Orders\Widget;
use Middag\WordPress\Tests\Runtime\Fixture\BootRecorder;
use Middag\WordPress\Tests\Runtime\Fixture\FixtureHookFacade;
use Middag\WordPress\Tests\Runtime\Fixture\OrdersKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\ServiceNotFoundException;

/**
 * WP-011, "Private by default, host entries".
 *
 * @internal
 */
#[CoversClass(WpKernel::class)]
final class HostVisibilityTest extends TestCase
{
    /** Ids the framework's KernelPasses publishes by name: aliases carry no tag. */
    private const array FRAMEWORK_LISTED = ['service_container', 'validator', 'middag.hook_register_locator'];

    protected function setUp(): void
    {
        WpKernel::resetAll();
        BootRecorder::reset();
        OrdersKernel::init();
    }

    protected function tearDown(): void
    {
        WpKernel::resetAll();
        BootRecorder::reset();
    }

    #[Test]
    public function everythingIsPrivateByDefault(): void
    {
        $container = OrdersKernel::container();
        self::assertInstanceOf(ContainerBuilder::class, $container);

        foreach ($container->getDefinitions() as $id => $definition) {
            // A facade accessor is public by design: the swap pass decorates its id and the visibility pass publishes it.
            if (!$definition->isPublic() || \in_array($id, [...self::FRAMEWORK_LISTED, FixtureHookFacade::getFacadeAccessor()], true)) {
                continue;
            }

            self::assertTrue($definition->hasTag(HostVisibilityPass::HOST_ENTRY_TAG), sprintf('"%s" is public without the host entry tag.', $id));
        }

        foreach ([OrderService::class, WpTableNames::class, ConfigResolverInterface::class] as $id) {
            try {
                $container->get($id);
                self::fail(sprintf('"%s" must not be readable by id.', $id));
            } catch (ServiceNotFoundException) {
                self::assertFalse($container->has($id));
            }
        }
    }

    #[Test]
    public function accessorsAndHostEntriesArePublic(): void
    {
        self::assertInstanceOf(Widget::class, OrdersKernel::get(Widget::class));
        self::assertInstanceOf(WpHookRegisters::class, OrdersKernel::get(WpHookRegisters::class));
        self::assertTrue(OrdersKernel::container()->has(ConnectionAdapterInterface::class));
        self::assertTrue(OrdersKernel::container()->has('middag.facade_swaps'));
    }
}
