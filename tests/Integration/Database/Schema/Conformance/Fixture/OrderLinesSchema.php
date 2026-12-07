<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Database\Schema\Conformance\Fixture;

use Middag\Framework\Database\Attribute\Column;
use Middag\Framework\Database\Attribute\Index;
use Middag\Framework\Database\Attribute\Key;
use Middag\Framework\Database\Attribute\Table;

/**
 * The order lines table of the fixture domain; its foreign key becomes a
 * plain key.
 *
 * @internal
 */
#[Table('order_lines')]
#[Column('id', 'bigint', notnull: true, sequence: true)]
#[Column('order_id', 'bigint', notnull: true, default: 0)]
#[Column('sku', 'char', length: 64, notnull: true, default: '')]
#[Column('quantity', 'int', length: 10, notnull: true, default: 1)]
#[Key('foreign', ['order_id'], name: 'order', reftable: 'orders', reffields: ['id'])]
#[Index('sku_idx', ['sku'])]
final class OrderLinesSchema {}
