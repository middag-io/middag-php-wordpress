<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Privacy\Fixture;

use Middag\WordPress\Runtime\WpPluginOptions;
use Middag\WordPress\Tests\Runtime\Fixture\FixturePluginKernel;

/**
 * A plugin whose modules declare two places of personal data, and that has no
 * other code of privacy.
 *
 * @internal
 */
final class PlacesKernel extends FixturePluginKernel
{
    protected static function plugin(): WpPluginOptions
    {
        return new WpPluginOptions(pluginFile: self::PLUGIN_FILE, componentName: 'places', tablePrefix: 'places_');
    }

    protected static function moduleDirectories(): array
    {
        return [[__DIR__, __NAMESPACE__ . '\Places\\', 'sourceDirectory' => 'Places']];
    }
}
