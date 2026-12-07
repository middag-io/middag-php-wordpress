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
use Middag\Framework\Database\Attribute\Table;

/**
 * The orders table of the fixture domain.
 *
 * @internal
 */
#[Table('orders')]
#[Column('id', 'bigint', notnull: true, sequence: true)]
#[Column('reference', 'char', length: 40, notnull: true, default: '')]
#[Column('status', 'char', length: 20, notnull: true, default: 'open')]
#[Column('total', 'int', length: 10, notnull: true, default: 0)]
#[Column('notes', 'text')]
#[Index('reference_idx', ['reference'], unique: true)]
#[Index('status_idx', ['status'])]
final class OrdersSchema {}
