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

use Middag\WordPress\Runtime\WpPluginOptions;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * A plugin that writes a site value into a container parameter.
 *
 * @internal
 */
final class ParameterKernel extends FixturePluginKernel
{
    public const string PARAMETER = 'parameter.site_url';

    protected static function plugin(): WpPluginOptions
    {
        return new WpPluginOptions(pluginFile: self::PLUGIN_FILE, componentName: 'parameter', tablePrefix: 'parameter_');
    }

    protected static function services(ContainerBuilder $builder): void
    {
        $builder->setParameter(self::PARAMETER, 'https://example.org');
    }
}
