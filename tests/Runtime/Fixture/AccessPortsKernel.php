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
use Middag\Framework\Kernel\Container\HostVisibilityPass;
use Middag\WordPress\Runtime\WpProductOptions;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * A product that publishes the access gate, and that can unbind one access
 * port in services() to prove the boot fails closed without it.
 *
 * @internal
 */
final class AccessPortsKernel extends FixtureProductKernel
{
    /** The access port services() unbinds, or null to keep the bootstrap wiring. */
    public static ?string $unbind = null;

    protected static function product(): WpProductOptions
    {
        return new WpProductOptions(pluginFile: self::PLUGIN_FILE, componentName: 'access-ports', tablePrefix: 'access_ports_');
    }

    protected static function services(ContainerBuilder $builder): void
    {
        // The gate is registered with the framework passes, after the host
        // entries, so it is published by a pass that runs before the
        // visibility pass.
        $builder->addCompilerPass(
            new TagServicePass(HttpKernelFactory::ACCESS_GATE_ID, HostVisibilityPass::HOST_ENTRY_TAG),
            PassConfig::TYPE_BEFORE_OPTIMIZATION,
            HostVisibilityPass::PRIORITY + 1,
        );

        if (null === self::$unbind) {
            return;
        }

        if ($builder->hasAlias(self::$unbind)) {
            $builder->removeAlias(self::$unbind);
        }

        $builder->removeDefinition(self::$unbind);
    }
}
