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

use Middag\Framework\Kernel\Contract\ConfigResolverInterface;
use Middag\WordPress\Config\WpConfigResolver;
use Middag\WordPress\Tests\Runtime\Fixture\DumpKernel;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * WP-002: a plugin that names no settings of its own is told so, once per
 * build of its container, and keeps the library's names.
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
    public function aPluginThatNamesNoSettingsIsToldWhenItsContainerIsBuilt(): void
    {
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
