<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Bus\Fixture;

use Middag\Framework\Bus\Contract\CommandInterface;

/**
 * Work that runs for long, of a type that says nothing about its delivery:
 * the application declares it in its messenger options.
 *
 * @internal
 */
final readonly class LongWorkCommand implements CommandInterface
{
    public function __construct(public int $seconds) {}

    public function toPayload(): array
    {
        return ['seconds' => $this->seconds];
    }

    public static function fromPayload(array $payload): static
    {
        return new self((int) ($payload['seconds'] ?? 0));
    }
}
