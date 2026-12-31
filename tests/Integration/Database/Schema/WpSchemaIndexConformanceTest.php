<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Database\Schema;

use Middag\Framework\Database\Conformance\SchemaIndexConformanceTestCase;
use Middag\Framework\Database\Contract\SchemaBuilderAdapterInterface;
use Middag\Framework\Database\Schema\SchemaBuilder;
use Middag\WordPress\Database\Schema\WpDbDeltaSchemaBuilderAdapter;
use Middag\WordPress\Database\WpTableNames;
use wpdb;

/**
 * The indexes of a table made by `dbDelta()`, over a real WordPress.
 *
 * @internal
 */
final class WpSchemaIndexConformanceTest extends SchemaIndexConformanceTestCase
{
    protected function createAdapter(): SchemaBuilderAdapterInterface
    {
        $wpdb = $GLOBALS['wpdb'];
        self::assertInstanceOf(wpdb::class, $wpdb);

        return new WpDbDeltaSchemaBuilderAdapter($wpdb, new WpTableNames($wpdb, 'kit_'), new SchemaBuilder());
    }
}
