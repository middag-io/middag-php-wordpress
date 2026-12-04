<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Database\Schema\Fixtures;

use Middag\Framework\Database\Attribute\Column;
use Middag\Framework\Database\Attribute\Index;
use Middag\Framework\Database\Attribute\Key;
use Middag\Framework\Database\Attribute\Table;

/**
 * @internal
 */
#[Table('widgets', comment: 'Widgets')]
#[Column('id', 'bigint', notnull: true, sequence: true)]
#[Column('title', 'char', length: 100, notnull: true, default: 'untitled')]
#[Column('quantity', 'int', length: 10, notnull: true, default: 0)]
#[Column('notes', 'text')]
#[Key('primary', ['id'], name: 'primary')]
#[Key('foreign', ['owner_id'], name: 'owner', reftable: 'owners', reffields: ['id'])]
#[Index('title_idx', ['title'])]
#[Index('quantity_uniq', ['quantity', 'title'], unique: true)]
final class WidgetsSchema {}
