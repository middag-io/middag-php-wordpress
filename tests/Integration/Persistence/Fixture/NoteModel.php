<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Persistence\Fixture;

use Middag\Framework\Persistence\Model;
use Middag\Framework\Persistence\OwnsModelSlot;

/**
 * A Model of a fixture product, with the product's own slot.
 *
 * @internal
 */
final class NoteModel extends Model
{
    use OwnsModelSlot;

    protected string $table = 'notes';

    protected array $fillable = ['title', 'body', 'rank'];
}
