<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Http\Inertia;

use Closure;
use Middag\Framework\Http\HttpKernelFactory;
use Middag\Framework\Http\Inertia\InertiaConfiguration;
use Middag\Framework\Http\Inertia\InertiaFactory;
use Middag\Framework\Http\Inertia\InertiaManager;
use Middag\Framework\Http\Inertia\InertiaRequestListener;
use Middag\Framework\Http\Inertia\InertiaVersionManager;
use Middag\Framework\Http\Inertia\SharedPropsProviderInterface;
use Middag\WordPress\Http\Inertia\WpInertiaConfiguration;
use Middag\WordPress\Runtime\WpBootstrap;
use Middag\WordPress\Runtime\WpComponentContext;
use Middag\WordPress\Runtime\WpProductOptions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * WP-011, "Inertia has one writer": the framework's listener carries the
 * product's configuration and writes on the main request only.
 *
 * @internal
 */
#[CoversClass(WpBootstrap::class)]
#[CoversClass(WpInertiaConfiguration::class)]
final class WpInertiaListenerWiringTest extends TestCase
{
    use InertiaHarness;

    #[Test]
    public function theListenerCarriesTheProductConfiguration(): void
    {
        $builder = new ContainerBuilder();
        (new WpBootstrap(
            new WpComponentContext('acme', '3.1.4'),
            new WpProductOptions(pluginFile: __DIR__ . '/acme.php', componentName: 'acme', tablePrefix: 'acme_'),
        ))->configure($builder);
        HttpKernelFactory::register($builder);

        $configuration = $builder->getDefinition(InertiaConfiguration::class);
        self::assertSame([WpInertiaConfiguration::class, 'create'], $configuration->getFactory());
        self::assertSame([], array_filter($configuration->getArguments(), static fn (mixed $argument): bool => $argument instanceof Closure), 'the dump holds no closure');

        $listener = $builder->getDefinition(HttpKernelFactory::INERTIA_REQUEST_LISTENER_ID);
        self::assertEquals(new Reference(InertiaConfiguration::class, ContainerBuilder::NULL_ON_INVALID_REFERENCE), $listener->getArgument(1));
        $providers = $listener->getArgument(3);
        self::assertInstanceOf(TaggedIteratorArgument::class, $providers);
        self::assertSame(SharedPropsProviderInterface::TAG, $providers->getTag());

        $built = WpInertiaConfiguration::create(new WpComponentContext('acme', '3.1.4'));
        self::assertSame('3.1.4', $built->version);
        self::assertSame('acme-app', $built->appId);
        self::assertNull($built->urlGenerator);
    }

    #[Test]
    public function aSubRequestWritesNothing(): void
    {
        InertiaFactory::reset();
        InertiaVersionManager::reset();
        InertiaManager::flush();

        $stack = new RequestStack();
        $provided = 0;
        $provider = new class($provided) implements SharedPropsProviderInterface {
            public function __construct(private int &$calls) {}

            public function provide(Request $request): array
            {
                ++$this->calls;

                return ['product' => 'acme'];
            }
        };
        $listener = new InertiaRequestListener($stack, WpInertiaConfiguration::create(new WpComponentContext('acme', '3.1.4')), null, ['acme.props' => $provider]);
        $sub = Request::create('/sub');
        $stack->push($sub);

        $listener->onRequest(new RequestEvent($this->kernelStub(), $sub, HttpKernelInterface::SUB_REQUEST));

        self::assertSame(0, $provided, 'no provider is called');
        self::assertFalse($listener->hasRecorded());
        self::assertFalse(InertiaFactory::isBound($stack), 'the request stack is not bound');
        self::assertSame([], InertiaManager::getShared());
    }
}
