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
use Middag\Framework\Database\Attribute\Key;
use Middag\Framework\Database\Attribute\Table;

/**
 * @internal
 */
#[Table('owners')]
#[Column('id', 'bigint', notnull: true)]
#[Column('name', 'char', length: 50, notnull: true)]
#[Key('primary', ['id'], name: 'primary')]
final class OwnersSchema {}
