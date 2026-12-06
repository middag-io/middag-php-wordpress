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

use Middag\Framework\Http\HttpKernelFactory;
use Middag\WordPress\Exception\KernelBootException;
use Middag\WordPress\Runtime\WpAccessCheck;
use Middag\WordPress\Tests\Runtime\Fixture\AlwaysValidCsrfVerifier;
use Middag\WordPress\Tests\Runtime\Fixture\CallbackPass;
use Middag\WordPress\Tests\Runtime\Fixture\DumpKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

/**
 * WP-008, rule 3, and WP-011: the warm boot loads only a dump that the access
 * check verified at its cold build, because a cold build that fails the check
 * writes no dump.
 *
 * @internal
 */
#[CoversClass(WpAccessCheck::class)]
final class ContainerDumpAccessCheckTest extends DumpTestCase
{
    protected function tearDown(): void
    {
        DumpKernel::$change = null;
        parent::tearDown();
    }

    #[Test]
    public function aBuildThatFailsTheCheckWritesNoDump(): void
    {
        DumpKernel::$change = static function (ContainerBuilder $builder): void {
            $builder->addCompilerPass(new CallbackPass(static function (ContainerBuilder $container): void {
                $container->getDefinition(HttpKernelFactory::ACCESS_GATE_ID)->setArgument(4, new Definition(AlwaysValidCsrfVerifier::class));
            }), PassConfig::TYPE_AFTER_REMOVING, \PHP_INT_MIN);
        };
        DumpKernel::init();

        try {
            DumpKernel::container();
            self::fail('The changed access composition must fail the boot.');
        } catch (KernelBootException $kernelBootException) {
            self::assertStringContainsString(AlwaysValidCsrfVerifier::class, (string) $kernelBootException->getPrevious()?->getMessage());
            self::assertSame([], $this->dumpFiles());
        }
    }
}
