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
use Middag\WordPress\Tests\Database\Schema\Fixtures\WidgetsSchema;

/**
 * Product whose activation and uninstall steps are recorded, with tables.
 *
 * @internal
 */
final class LifecycleKernel extends FixtureProductKernel
{
    /** @var list<string> */
    public static array $calls = [];

    public static int $schemaVersion = 0;

    protected static function product(): WpProductOptions
    {
        return new WpProductOptions(
            pluginFile: self::PLUGIN_FILE,
            componentName: 'lifecycle',
            tablePrefix: 'lifecycle_',
            schemaVersion: self::$schemaVersion,
        );
    }

    protected static function schemaClasses(): array
    {
        return [WidgetsSchema::class];
    }

    protected static function onActivate(): void
    {
        self::$calls[] = 'activate';
    }

    protected static function onUninstall(): void
    {
        self::$calls[] = 'uninstall';
    }
}
