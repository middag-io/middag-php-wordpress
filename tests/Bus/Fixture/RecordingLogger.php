<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Bus\Fixture;

use Psr\Log\AbstractLogger;
use Stringable;

/**
 * @internal
 */
final class RecordingLogger extends AbstractLogger
{
    /** @var list<array{level: string, message: string, context: array<array-key, mixed>}> */
    public array $records = [];

    public function log($level, string|Stringable $message, array $context = []): void
    {
        $this->records[] = ['level' => (string) $level, 'message' => (string) $message, 'context' => $context];
    }

    /**
     * @return list<string> the messages at a level, with the placeholders filled
     */
    public function lines(string $level): array
    {
        $lines = [];

        foreach ($this->records as $record) {
            if ($record['level'] !== $level) {
                continue;
            }

            $line = $record['message'];

            foreach ($record['context'] as $key => $value) {
                if (\is_scalar($value)) {
                    $line = str_replace('{' . $key . '}', (string) $value, $line);
                }
            }

            $lines[] = $line;
        }

        return $lines;
    }
}
