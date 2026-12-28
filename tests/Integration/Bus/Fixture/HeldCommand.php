<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Bus\Fixture;

use Middag\Framework\Bus\Attribute\Delivery;
use Middag\Framework\Bus\Contract\CommandInterface;
use Middag\Framework\Bus\Enum\OnLost;

/**
 * Work that must not run twice: a lost delivery waits for a person.
 *
 * @internal
 */
#[Delivery(onLost: OnLost::Hold)]
final readonly class HeldCommand implements CommandInterface
{
    public function __construct(public string $value) {}

    public function toPayload(): array
    {
        return ['value' => $this->value];
    }

    public static function fromPayload(array $payload): static
    {
        return new self((string) ($payload['value'] ?? ''));
    }
}
