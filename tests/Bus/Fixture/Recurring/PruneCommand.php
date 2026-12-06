<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Bus\Fixture\Recurring;

use Middag\Framework\Bus\Contract\CommandInterface;

/**
 * A recurring command of the fixtures; the handler records each run.
 *
 * @internal
 */
final readonly class PruneCommand implements CommandInterface
{
    public function __construct(public string $scope = 'all') {}

    public function toPayload(): array
    {
        return ['scope' => $this->scope];
    }

    public static function fromPayload(array $payload): static
    {
        return new self((string) ($payload['scope'] ?? 'all'));
    }
}
