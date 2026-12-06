<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Database;

use Middag\Framework\Database\Conformance\ConnectionDialectConformanceTestCase;
use Middag\Framework\Database\Contract\ConnectionAdapterInterface;
use Middag\WordPress\Database\WpdbConnectionAdapter;
use Middag\WordPress\Database\WpTableNames;
use PHPUnit\Framework\Attributes\CoversClass;
use wpdb;

/**
 * The framework's connection and dialect conformance kit, run on the wpdb
 * adapter over a real WordPress and a real MySQL or MariaDB database: bound
 * parameters, the affected-row count of execute() (n and 0 rows, a guarded
 * claim inside and outside a transaction, DDL after a DML), updateOrInsert()
 * of an identical row, transactions and the dialect's SQL.
 *
 * @internal
 */
#[CoversClass(WpdbConnectionAdapter::class)]
final class WpdbConnectionDialectConformanceTest extends ConnectionDialectConformanceTestCase
{
    protected function createConnection(): ConnectionAdapterInterface
    {
        $wpdb = $GLOBALS['wpdb'];
        self::assertInstanceOf(wpdb::class, $wpdb);

        return new WpdbConnectionAdapter($wpdb, new WpTableNames($wpdb, ''));
    }
}
