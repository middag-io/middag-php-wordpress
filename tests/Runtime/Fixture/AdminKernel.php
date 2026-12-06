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

use Closure;
use Middag\WordPress\Runtime\WpProductOptions;
use Middag\WordPress\Security\WpCapabilityMap;
use Middag\WordPress\Tests\Runtime\Fixture\Admin\ThingsController;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * A product with admin routes: its controller is discovered from
 * `Fixture/Admin` and read by id to load its routes into the router.
 *
 * @internal
 */
final class AdminKernel extends FixtureProductKernel
{
    /** The capability map: two domain keys, each mapped to a capability the plugin registers. */
    public const array CAPABILITIES = [
        'things.view' => 'admin_fixture_things_view',
        'things.report' => 'admin_fixture_things_report',
    ];

    /** @var null|Closure(ContainerBuilder): void a test's change to the container */
    public static ?Closure $change = null;

    protected static function product(): WpProductOptions
    {
        return new WpProductOptions(
            pluginFile: self::PLUGIN_FILE,
            componentName: 'admin-fixture',
            tablePrefix: 'admin_fixture_',
            capabilities: new WpCapabilityMap(self::CAPABILITIES, array_values(self::CAPABILITIES)),
        );
    }

    protected static function moduleDirectories(): array
    {
        return [[__DIR__, 'Middag\WordPress\Tests\Runtime\Fixture\Admin\\', 'sourceDirectory' => 'Admin']];
    }

    protected static function hostEntries(): array
    {
        return [ThingsController::class];
    }

    protected static function services(ContainerBuilder $builder): void
    {
        if (self::$change instanceof Closure) {
            (self::$change)($builder);
        }
    }
}
