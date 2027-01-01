<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Runtime;

use ArrayObject;
use Middag\Framework\Kernel\Container\HostVisibilityPass;
use Middag\Framework\Kernel\Contract\ConfigResolverInterface;
use Middag\WordPress\Tests\Runtime\Fixture\DumpKernel;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

/**
 * WP-002: the settings of a plugin have the names of its component, and the
 * container of the kernel gives no other name to the reader.
 *
 * @internal
 */
final class SettingsNamesTest extends DumpTestCase
{
    protected function tearDown(): void
    {
        DumpKernel::$change = null;
        parent::tearDown();
    }

    #[Test]
    public function aPluginThatSaysNothingReadsOnlyTheNamesOfItsComponent(): void
    {
        $GLOBALS['__wp_test_options']['middaglib_sender'] = 'old';
        $GLOBALS['__wp_test_options']['middaglib_other'] = 'old';
        DumpKernel::$change = static function (ContainerBuilder $builder): void {
            $builder->register('settings.in.use', ArrayObject::class)
                ->setArguments([[new Reference(ConfigResolverInterface::class)]])
                ->addTag(HostVisibilityPass::HOST_ENTRY_TAG);
        };
        DumpKernel::init();
        $inUse = DumpKernel::container()->get('settings.in.use');
        self::assertInstanceOf(ArrayObject::class, $inUse);
        $settings = $inUse[0];
        self::assertInstanceOf(ConfigResolverInterface::class, $settings);
        $name = 'dumped';
        $GLOBALS['__wp_test_options'][$name . '_sender'] = 'new';

        self::assertSame('new', $settings->get('sender'));
        self::assertSame('', $settings->get('other'));
    }
}
