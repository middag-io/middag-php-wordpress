<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Console\App\src;

use Middag\Framework\Bus\Contract\CommandInterface;
use Symfony\Component\Messenger\Attribute\AsMessage;

#[AsMessage(transport: 'orders')]
final readonly class Order implements CommandInterface
{
    public function toPayload(): array
    {
        return [];
    }

    public static function fromPayload(array $payload): static
    {
        return new self();
    }
}
