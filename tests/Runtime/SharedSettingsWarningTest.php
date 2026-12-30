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

use ArrayObject;
use Middag\Framework\Kernel\Container\HostVisibilityPass;
use Middag\Framework\Kernel\Contract\ConfigResolverInterface;
use Middag\WordPress\Config\WpConfigResolver;
use Middag\WordPress\Tests\Runtime\Fixture\DumpKernel;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

/**
 * WP-002: the settings of a plugin have the names of its component. One that
 * registers the reader with no prefix is told so, once per build of its container.
 *
 * @internal
 */
final class SharedSettingsWarningTest extends DumpTestCase
{
    protected function tearDown(): void
    {
        DumpKernel::$change = null;
        parent::tearDown();
    }

    #[Test]
    public function thePluginThatSaysNothingReadsTheNamesOfItsComponentAndThenTheSharedOnes(): void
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
        self::assertSame('old', $settings->get('other'));
        self::assertStringNotContainsString('gave its settings no name of its own', $this->log());
    }

    #[Test]
    public function aPluginThatRegistersTheReaderWithNoNameIsToldWhenItsContainerIsBuilt(): void
    {
        DumpKernel::$change = static function (ContainerBuilder $builder): void {
            $builder->register(ConfigResolverInterface::class, WpConfigResolver::class);
        };

        DumpKernel::init();
        self::assertSame(1, substr_count($this->log(), 'gave its settings no name of its own'));
        self::assertStringContainsString(DumpKernel::class, $this->log());
    }

    #[Test]
    public function aPluginWithItsOwnNamesIsNotWarned(): void
    {
        DumpKernel::$change = static function (ContainerBuilder $builder): void {
            $builder->register(ConfigResolverInterface::class, WpConfigResolver::class)->setArguments(['ACME_', 'acme_']);
        };

        DumpKernel::init();

        self::assertStringNotContainsString('gave its settings no name of its own', $this->log());
    }
}
