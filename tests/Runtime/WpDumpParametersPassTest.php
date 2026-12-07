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
use Middag\Framework\Bus\DependencyInjection\MessengerConfigurator;
use Middag\Framework\Bus\DependencyInjection\RecurringCommandPass;
use Middag\Framework\Kernel\Container\KernelPasses;
use Middag\WordPress\Exception\KernelBootException;
use Middag\WordPress\Runtime\WpDumpParametersPass;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Tests\Runtime\Fixture\ParameterKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;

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

    #[Test]
    public function anUnlistedBuildParameterStillThereFails(): void
    {
        $builder = new ContainerBuilder();
        // Depending on the Symfony version an array build parameter is kept
        // for placeholder resolution, and the dump then writes it: one that
        // is still there when the guard runs is refused like any other name.
        $builder->setParameter('.acme.dsns', ['async' => 'doctrine://user:secret@db/queue']);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('".acme.dsns"');

        (new WpDumpParametersPass())->process($builder);
    }

    #[Test]
    public function theFrameworksTransportsParameterIsDroppedBeforeTheCheck(): void
    {
        $builder = new ContainerBuilder();
        KernelPasses::register($builder);
        $builder->setParameter(MessengerConfigurator::TRANSPORTS_PARAMETER, ['async' => ['dsn' => 'doctrine://user:secret@db/queue']]);
        $builder->setParameter(RecurringCommandPass::READY_PARAMETER, true);
        $builder->addCompilerPass(new WpDumpParametersPass(), PassConfig::TYPE_AFTER_REMOVING, WpDumpParametersPass::PRIORITY);

        $builder->compile();

        self::assertFalse($builder->hasParameter(MessengerConfigurator::TRANSPORTS_PARAMETER), 'the framework drops the transports and their DSNs before the dump');
        self::assertFalse($builder->hasParameter(RecurringCommandPass::READY_PARAMETER), 'Symfony removes a scalar build parameter');
        self::assertStringNotContainsString('secret', (new PhpDumper($builder))->dump());
    }

    #[Test]
    public function aSiteValueFails(): void
    {
        $builder = new ContainerBuilder();
        $builder->setParameter('acme.api_key', 'secret');

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('"acme.api_key"');

        (new WpDumpParametersPass())->process($builder);
    }
}
