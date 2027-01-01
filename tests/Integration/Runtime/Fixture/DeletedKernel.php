<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Runtime\Fixture;

use Middag\Framework\Database\Schema\SchemaBuilder;
use Middag\WordPress\Database\Schema\WpDbDeltaSchemaBuilderAdapter;
use Middag\WordPress\Database\WpTableNames;
use Middag\WordPress\Runtime\WpPluginOptions;
use Middag\WordPress\Tests\Integration\Multisite\Fixture\NotesSchema;
use Middag\WordPress\Tests\Runtime\Fixture\FixturePluginKernel;

/**
 * A plugin in the plugin directory of the site, whose uninstall removes its
 * tables.
 *
 * @internal
 */
final class DeletedKernel extends FixturePluginKernel
{
    public const string PLUGIN = 'middaglib-deleted/middaglib-deleted.php';

    protected static function plugin(): WpPluginOptions
    {
        return new WpPluginOptions(WP_PLUGIN_DIR . '/' . self::PLUGIN, 'middaglib-deleted', 'mdel_', 1, failureTable: true);
    }

    protected static function schemaClasses(): array
    {
        return [NotesSchema::class];
    }

    protected static function onUninstall(): void
    {
        global $wpdb;

        (new WpDbDeltaSchemaBuilderAdapter($wpdb, new WpTableNames($wpdb, 'mdel_'), new SchemaBuilder()))->dropTable('notes');
    }
}
