<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Http\Fixture;

use Middag\WordPress\Http\Routing\RestRouteRegistrar;
use Middag\WordPress\Runtime\WpPluginOptions;
use Middag\WordPress\Tests\Integration\Http\Fixture\RestTwin\NestingController;
use Middag\WordPress\Tests\Runtime\Fixture\FixturePluginKernel;

/**
 * A second REST plugin on the same site as RestFixtureKernel, for the
 * serving-plugin proofs with two REST plugins (WP-011, "Serving plugin").
 *
 * @internal
 */
final class RestTwinKernel extends FixturePluginKernel
{
    public const string COMPONENT = 'rest-twin';

    protected static function plugin(): WpPluginOptions
    {
        return new WpPluginOptions(pluginFile: self::PLUGIN_FILE, componentName: self::COMPONENT, tablePrefix: 'rest_twin_');
    }

    protected static function moduleDirectories(): array
    {
        return [[__DIR__, 'Middag\WordPress\Tests\Integration\Http\Fixture\RestTwin\\', 'sourceDirectory' => 'RestTwin']];
    }

    protected function wire(): void
    {
        $this->on('rest_api_init', static function (): void {
            $listed = self::get(RestRouteRegistrar::class);

            if ($listed instanceof RestRouteRegistrar) {
                $listed->addController(NestingController::class);
                $listed->register();
            }
        });
    }
}
