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

use Middag\Framework\Http\Inertia\InertiaConfiguration;
use Middag\WordPress\Runtime\WpProductOptions;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * A product that overrides the InertiaConfiguration definition in services().
 *
 * @internal
 */
final class InertiaOverrideKernel extends FixtureProductKernel
{
    protected static function product(): WpProductOptions
    {
        return new WpProductOptions(pluginFile: self::PLUGIN_FILE, componentName: 'inertia-override', tablePrefix: 'inertia_override_');
    }

    protected static function hostEntries(): array
    {
        return [InertiaConfiguration::class];
    }

    protected static function services(ContainerBuilder $builder): void
    {
        $builder->register(InertiaConfiguration::class, InertiaConfiguration::class)
            ->setArguments(['$appId' => 'product-app', '$version' => 'product-1']);
    }
}
