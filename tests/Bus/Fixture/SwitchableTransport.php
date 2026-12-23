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

use RuntimeException;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Transport\TransportInterface;

/**
 * An in-memory transport whose writes throw once {@see $fail} is set.
 *
 * @internal
 */
final class SwitchableTransport implements TransportInterface
{
    public bool $fail = false;

    public string $refusal = 'the host queue refused the write';

    public function __construct(public readonly InMemoryTransport $inner = new InMemoryTransport()) {}

    public function send(Envelope $envelope): Envelope
    {
        if ($this->fail) {
            throw new RuntimeException($this->refusal);
        }

        return $this->inner->send($envelope);
    }

    public function get(): iterable
    {
        return $this->inner->get();
    }

    public function ack(Envelope $envelope): void
    {
        $this->inner->ack($envelope);
    }

    public function reject(Envelope $envelope): void
    {
        $this->inner->reject($envelope);
    }
}
