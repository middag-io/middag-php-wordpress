<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Runtime\Fixture;

use Middag\Framework\Http\HttpKernelFactory;
use Middag\WordPress\Runtime\WpProductOptions;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

/**
 * A product with one autowired probe of the host ports, published as a host
 * entry so a test reads it from the compiled container.
 *
 * @internal
 */
final class HostBindingsKernel extends FixtureProductKernel
{
    protected static function product(): WpProductOptions
    {
        return new WpProductOptions(pluginFile: self::PLUGIN_FILE, componentName: 'host-bindings', tablePrefix: 'host_bindings_');
    }

    protected static function hostEntries(): array
    {
        return [HostBindingsProbe::class];
    }

    protected static function services(ContainerBuilder $builder): void
    {
        $builder->register(HostBindingsProbe::class, HostBindingsProbe::class)
            ->setAutowired(true)
            ->setArgument('$inertiaListener', new Reference(HttpKernelFactory::INERTIA_REQUEST_LISTENER_ID));
    }
}
