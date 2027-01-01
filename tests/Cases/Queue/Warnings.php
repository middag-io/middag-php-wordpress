<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Cases\Queue;

use Psr\Log\AbstractLogger;
use Stringable;

/** The log of every worker, where whoever operates the site is warned. */
final class Warnings extends AbstractLogger
{
    /** @var list<array{type: string, mayHaveHappened: bool}> since the last time somebody read it */
    private array $new = [];

    /** @param array<string, mixed> $context */
    public function log(mixed $level, string|Stringable $message, array $context = []): void
    {
        // One is of the library with no host, and the other of the queue of WordPress.
        if ($level === 'warning' && preg_match('/(declare it with|add) #\[Delivery\]/', (string) $message) === 1) {
            $this->new[] = ['type' => QueueAdapter::typeOf($context['class'] ?? $context['message_class']), 'mayHaveHappened' => str_contains((string) $message, 'the work may have run')];
        }
    }

    /**
     * What the library said, with nothing taken out: a second warning of a type is
     * there when the library gives it.
     *
     * @return array{warned: list<string>, may_have_happened: list<string>}
     */
    public function read(): array
    {
        [$new, $this->new] = [$this->new, []];

        return [
            'warned' => array_column($new, 'type'),
            'may_have_happened' => array_column(array_filter($new, static fn (array $one): bool => $one['mayHaveHappened']), 'type'),
        ];
    }
}
