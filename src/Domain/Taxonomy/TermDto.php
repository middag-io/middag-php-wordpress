<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Domain\Taxonomy;

/**
 * Host-neutral shape for a WordPress term.
 *
 * @internal
 */
final readonly class TermDto
{
    public function __construct(
        public int $id,
        public string $taxonomy,
        public string $slug,
        public string $name,
        public ?int $parentId = null,
    ) {}
}
