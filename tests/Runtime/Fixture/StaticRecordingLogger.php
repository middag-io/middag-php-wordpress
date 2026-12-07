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

use Psr\Log\AbstractLogger;
use RuntimeException;
use Stringable;

/**
 * A logger a container builds by class: it keeps what reaches it in a static
 * list, so a test reads it without taking the service from the container. With
 * $fail set, it throws as a broken sink does.
 *
 * @internal
 */
final class StaticRecordingLogger extends AbstractLogger
{
    /** @var list<array{level: string, message: string, context: array<string, mixed>}> */
    public static array $records = [];

    public static bool $fail = false;

    public function log($level, string|Stringable $message, array $context = []): void
    {
        if (self::$fail) {
            throw new RuntimeException('The sink is down.');
        }

        self::$records[] = ['level' => (string) $level, 'message' => (string) $message, 'context' => $context];
    }

    public static function reset(): void
    {
        self::$records = [];
        self::$fail = false;
    }
}
