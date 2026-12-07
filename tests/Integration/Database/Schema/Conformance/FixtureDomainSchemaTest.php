<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Database\Schema\Conformance;

use Middag\WordPress\Database\Schema\Conformance\PluginSchemaConformanceTestCase;
use Middag\WordPress\Tests\Integration\Database\Schema\Conformance\Fixture\OrderLinesSchema;
use Middag\WordPress\Tests\Integration\Database\Schema\Conformance\Fixture\OrdersSchema;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * The schema kit of the package (WP-012 rule 46) on a fixture domain, on a
 * real WordPress and database.
 *
 * @internal
 */
#[CoversClass(PluginSchemaConformanceTestCase::class)]
final class FixtureDomainSchemaTest extends PluginSchemaConformanceTestCase
{
    protected function schemaClasses(): array
    {
        return [OrdersSchema::class, OrderLinesSchema::class];
    }

    protected function domainColumns(): array
    {
        return [
            'orders' => ['id', 'reference', 'status', 'total'],
            'order_lines' => ['id', 'order_id', 'sku', 'quantity'],
        ];
    }

    protected function productPrefix(): string
    {
        return 'acme_kit_';
    }
}
