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
 * Host-neutral shape for a WordPress taxonomy.
 *
 * @internal
 */
final readonly class TaxonomyDto
{
    /**
     * @param list<string> $objectTypes
     */
    public function __construct(
        public string $slug,
        public string $singular,
        public string $plural,
        public array $objectTypes = [],
        public bool $hierarchical = false,
    ) {}
}
