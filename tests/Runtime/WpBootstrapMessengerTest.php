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

use Middag\WordPress\Bus\DependencyInjection\WpMessengerPass;
use Middag\WordPress\Bus\WpActionSchedulerTransportFactory;
use Middag\WordPress\Bus\WpFailureTransportFactory;
use Middag\WordPress\Runtime\WpBootstrap;
use Middag\WordPress\Runtime\WpComponentContext;
use Middag\WordPress\Runtime\WpProductOptions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Messenger\Transport\TransportFactoryInterface;

/**
 * WP-010, rule 18: `configure()` registers the two transport factories and
 * the pass, and no transport: the product declares its transports in
 * `MessengerOptions`.
 *
 * @internal
 */
#[CoversClass(WpBootstrap::class)]
final class WpBootstrapMessengerTest extends TestCase
{
    #[Test]
    public function configureRegistersOnlyFactoriesAndPass(): void
    {
        $builder = new ContainerBuilder();
        (new WpBootstrap(new WpComponentContext('acme', '1.0.0'), new WpProductOptions('/tmp/acme/acme.php', 'acme', 'acme_', 1, failureTable: 'acme_failed')))->configure($builder);

        $factories = [];
        foreach ($builder->getDefinitions() as $id => $definition) {
            $class = $definition->getClass();

            if ($class !== null && is_subclass_of($class, TransportFactoryInterface::class)) {
                $factories[] = $id;
            }

            self::assertStringStartsNotWith('messenger.transport.', $id, 'configure() declares no transport');
        }

        sort($factories);
        self::assertSame([WpActionSchedulerTransportFactory::class, WpFailureTransportFactory::class], $factories);

        $passes = array_filter($builder->getCompilerPassConfig()->getBeforeOptimizationPasses(), static fn (object $pass): bool => $pass instanceof WpMessengerPass);
        self::assertCount(1, $passes);
    }
}
