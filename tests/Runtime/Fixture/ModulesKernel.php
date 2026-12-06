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

/**
 * A product whose one module row is the module set a test chooses.
 *
 * @internal
 */
final class ModulesKernel extends FixtureProductKernel
{
    public const string ORDERED = 'Ordered';

    public const string CYCLE = 'Cycle';

    public const string MISSING = 'Missing';

    public const string THROWING = 'Throwing';

    public const string OWNED = 'Owned';

    public static string $set = self::ORDERED;

    protected static function product(): WpProductOptions
    {
        return new WpProductOptions(pluginFile: self::PLUGIN_FILE, componentName: 'modules', tablePrefix: 'modules_');
    }

    protected static function moduleDirectories(): array
    {
        return [[__DIR__ . '/ModuleSets', 'Middag\WordPress\Tests\Runtime\Fixture\ModuleSets\\' . self::$set . '\\', 'sourceDirectory' => self::$set]];
    }
}
