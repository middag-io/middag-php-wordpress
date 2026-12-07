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
use Middag\WordPress\Tests\Fixture\Catalog\CatalogService;

/**
 * A plugin whose module keeps its classes under `classes/`. With
 * {@see $sourceDirectory} null, the row names no source directory and
 * discovery looks for `src/`, which the root does not have.
 *
 * @internal
 */
final class CatalogKernel extends FixturePluginKernel
{
    public static ?string $sourceDirectory = 'classes';

    protected static function plugin(): WpPluginOptions
    {
        return new WpPluginOptions(pluginFile: self::PLUGIN_FILE, componentName: 'catalog', tablePrefix: 'catalog_');
    }

    protected static function moduleDirectories(): array
    {
        $row = [__DIR__ . '/modules/catalog', 'Middag\WordPress\Tests\Fixture\Catalog\\'];

        return [self::$sourceDirectory === null ? $row : [...$row, 'sourceDirectory' => self::$sourceDirectory]];
    }

    protected static function hostEntries(): array
    {
        return [CatalogService::class];
    }
}
