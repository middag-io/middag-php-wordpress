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

use Middag\Framework\Privacy\Contract\PersonalMessageInterface;

/**
 * A message about one student, which a teacher sends.
 *
 * @internal
 */
final readonly class GradeCommand implements PersonalMessageInterface
{
    public function __construct(public int $student, public string $grade) {}

    public function personId(): int
    {
        return $this->student;
    }

    public function fieldsLeftOut(): array
    {
        return [];
    }

    public function toPayload(): array
    {
        return ['student' => $this->student, 'grade' => $this->grade, 'token' => 'k-111'];
    }

    public static function fromPayload(array $payload): static
    {
        return new self($payload['student'], $payload['grade']);
    }
}
