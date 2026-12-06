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

use Middag\Framework\Bus\Contract\CommandInterface;

/**
 * A command whose handler records the WordPress user it ran as; with `fail`
 * the handler throws an unrecoverable exception once per value.
 *
 * @internal
 */
final readonly class UserProbeCommand implements CommandInterface
{
    public function __construct(public string $value, public bool $fail = false) {}

    public function toPayload(): array
    {
        return ['value' => $this->value, 'fail' => $this->fail];
    }

    public static function fromPayload(array $payload): static
    {
        return new self((string) ($payload['value'] ?? ''), (bool) ($payload['fail'] ?? false));
    }
}
