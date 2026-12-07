<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Multisite\Fixture;

use Middag\Framework\Database\Attribute\Column;
use Middag\Framework\Database\Attribute\Key;
use Middag\Framework\Database\Attribute\Table;

/**
 * The one table of the network fixture plugin.
 *
 * @internal
 */
#[Table('notes')]
#[Column('id', 'bigint', notnull: true, sequence: true)]
#[Column('title', 'char', length: 100, notnull: true, default: '')]
#[Key('primary', ['id'], name: 'primary')]
final class NotesSchema {}
