<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Runtime\Fixture;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * The payload of a new thing, mapped by the admin fixture's `create` action.
 *
 * @internal
 */
final readonly class ThingInput
{
    public function __construct(
        #[Assert\NotBlank]
        public string $name = '',
    ) {}
}
