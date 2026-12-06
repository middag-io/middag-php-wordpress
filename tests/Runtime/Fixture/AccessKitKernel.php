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

use Middag\WordPress\Runtime\WpProductOptions;
use Middag\WordPress\Security\WpCapabilityMap;

/**
 * The product the access conformance kits run against: its map holds the
 * keys the framework's kit grants; `unknown.capability` is not in it.
 *
 * @internal
 */
final class AccessKitKernel extends FixtureProductKernel
{
    public const string COMPONENT = 'access-kit';

    public const array CAPABILITIES = [
        'known.capability' => 'access_kit_known',
        'another.capability' => 'access_kit_another',
        'first.capability' => 'access_kit_first',
        'second.capability' => 'access_kit_second',
    ];

    protected static function moduleDirectories(): array
    {
        return [[__DIR__, 'Middag\WordPress\Tests\Runtime\Fixture\AccessKit\\', 'sourceDirectory' => 'AccessKit']];
    }

    protected static function product(): WpProductOptions
    {
        return new WpProductOptions(
            pluginFile: self::PLUGIN_FILE,
            componentName: self::COMPONENT,
            tablePrefix: 'access_kit_',
            capabilities: new WpCapabilityMap(self::CAPABILITIES, array_values(self::CAPABILITIES)),
        );
    }
}
