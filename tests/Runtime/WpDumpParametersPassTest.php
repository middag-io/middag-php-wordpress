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

use LogicException;
use Middag\WordPress\Exception\KernelBootException;
use Middag\WordPress\Runtime\WpDumpParametersPass;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Tests\Runtime\Fixture\ParameterKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * WP-011, "`WpBootstrap`": a container parameter outside the closed list
 * fails the compile and names itself.
 *
 * @internal
 */
#[CoversClass(WpDumpParametersPass::class)]
final class WpDumpParametersPassTest extends TestCase
{
    protected function setUp(): void
    {
        WpKernel::resetAll();
    }

    protected function tearDown(): void
    {
        WpKernel::resetAll();
    }

    #[Test]
    public function aParameterOutsideTheListFailsTheCompile(): void
    {
        ParameterKernel::init();

        try {
            ParameterKernel::container();
            self::fail('A parameter outside the list must fail the boot.');
        } catch (KernelBootException $kernelBootException) {
            $cause = $kernelBootException->getPrevious();
            self::assertInstanceOf(LogicException::class, $cause);
            self::assertStringContainsString('"' . ParameterKernel::PARAMETER . '"', $cause->getMessage());
        }
    }

    #[Test]
    public function theListedParametersPass(): void
    {
        $builder = new ContainerBuilder();
        $builder->setParameter('kernel.debug', false);

        (new WpDumpParametersPass())->process($builder);

        self::assertSame(['kernel.debug'], array_keys($builder->getParameterBag()->all()));
    }
}
