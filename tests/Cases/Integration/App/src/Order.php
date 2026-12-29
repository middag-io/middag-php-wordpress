<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Integration\App\src;

use Symfony\Component\Validator\Constraints\Email;
use Symfony\Component\Validator\Constraints\NotBlank;

final readonly class Order
{
    public function __construct(
        #[NotBlank]
        public ?string $name = null,
        #[NotBlank]
        #[Email]
        public ?string $email = null,
    ) {}
}
