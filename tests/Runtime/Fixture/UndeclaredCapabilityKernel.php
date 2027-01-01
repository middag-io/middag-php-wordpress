<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Runtime\Fixture;

use Middag\WordPress\Runtime\WpPluginOptions;
use Middag\WordPress\Security\WpCapabilityMap;

/**
 * A plugin whose routes require keys that its map does not have.
 *
 * @internal
 */
final class UndeclaredCapabilityKernel extends FixturePluginKernel
{
    public static bool $wired = false;

    protected static function plugin(): WpPluginOptions
    {
        return new WpPluginOptions(pluginFile: self::PLUGIN_FILE, componentName: 'undeclared-fixture', tablePrefix: 'undeclared_', capabilities: new WpCapabilityMap([], []));
    }

    protected static function moduleDirectories(): array
    {
        return [[__DIR__, 'Middag\WordPress\Tests\Runtime\Fixture\Front\\', 'sourceDirectory' => 'Front']];
    }

    protected function wire(): void
    {
        self::$wired = true;
    }
}
