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

use Middag\WordPress\Runtime\WpDebugDisplayPass;
use Middag\WordPress\Tests\Runtime\Fixture\DumpKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use stdClass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

/**
 * WP-009 rule 14: the three framework listeners that decide what a response
 * shows (the debug mark of `ApiResponses`, the exception render listener and
 * Symfony's router listener) take the display of errors, read in the request;
 * `kernel.debug` keeps governing the log level.
 *
 * @internal
 */
#[CoversClass(WpDebugDisplayPass::class)]
final class WpDebugDisplayPassTest extends DumpTestCase
{
    #[Test]
    public function theThreeResponseListenersTakeTheRuntimeDisplay(): void
    {
        $builder = new ContainerBuilder();
        $builder->setParameter('kernel.debug', true);

        foreach (WpDebugDisplayPass::DISPLAY_ARGUMENTS as $id => $index) {
            $builder->register($id, stdClass::class)->setArguments(array_fill(0, $index + 1, '%kernel.debug%'));
        }

        (new WpDebugDisplayPass())->process($builder);

        foreach (WpDebugDisplayPass::DISPLAY_ARGUMENTS as $id => $index) {
            $argument = $builder->getDefinition($id)->getArgument($index);
            self::assertInstanceOf(Definition::class, $argument, $id);
            self::assertSame([WpDebugDisplayPass::class, 'displayEnabled'], $argument->getFactory(), $id);
        }

        self::assertFalse(WpDebugDisplayPass::displayEnabled(), 'the unit process defines no WP_DEBUG');
    }

    #[Test]
    public function theDumpCallsTheFactoryInsteadOfAValue(): void
    {
        DumpKernel::init();

        $files = $this->dumpFiles();
        self::assertCount(1, $files);
        self::assertSame(3, substr_count((string) file_get_contents($files[0]), 'WpDebugDisplayPass::displayEnabled()'), 'the debug mark, the exception render listener and the router listener');
    }
}
