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

use Closure;
use Middag\WordPress\Bus\WpActionReceiver;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Symfony\Component\Messenger\Transport\TransportInterface;

/**
 * A host queue in memory, as Action Scheduler holds actions: `send()` stores
 * the argument the transport writes with its due time; `get()` hands the due
 * actions to a {@see WpActionReceiver}, as the task does for each action, and
 * completes an action the receiver dropped, as the host completes an action
 * whose task returned; `ack()` and `reject()` complete the action.
 *
 * @internal
 */
final class ActionQueue implements TransportInterface
{
    /** @var array<string, array{args: array<string, mixed>, dueAt: int}> */
    public array $rows = [];

    public function __construct(
        private readonly string $transport,
        private readonly SerializerInterface $serializer,
        private readonly LoggerInterface $logger,
        private readonly Closure $clock,
    ) {}

    public function send(Envelope $envelope): Envelope
    {
        $encoded = $this->serializer->encode($envelope);
        $id = bin2hex(random_bytes(8));
        $delay = $envelope->last(DelayStamp::class)?->getDelay() ?? 0;

        $this->rows[$id] = [
            'args' => ['id' => $id, 'origin' => 'action-scheduler', 'body' => $encoded['body'], 'headers' => $encoded['headers'], 'transport' => $this->transport, 'redelivery' => 0],
            'dueAt' => ($this->clock)() + (int) ceil($delay / 1000),
        ];

        return $envelope->with(new TransportMessageIdStamp($id));
    }

    /**
     * @param array<string, mixed> $args
     */
    public function insert(array $args): void
    {
        $this->rows[(string) $args['id']] = ['args' => $args, 'dueAt' => ($this->clock)()];
    }

    public function get(): iterable
    {
        $receiver = new WpActionReceiver($this->transport, $this->serializer, $this->logger, $this->clock, array_values($this->rows));
        $yielded = $receiver->get();
        $now = ($this->clock)();
        $ids = array_map(static fn (Envelope $envelope): string => (string) $envelope->last(TransportMessageIdStamp::class)?->getId(), [...$yielded]);

        foreach ($this->rows as $id => $row) {
            if ($row['dueAt'] <= $now && !\in_array($id, $ids, true)) {
                unset($this->rows[$id]);
            }
        }

        return $yielded;
    }

    public function ack(Envelope $envelope): void
    {
        unset($this->rows[(string) $envelope->last(TransportMessageIdStamp::class)?->getId()]);
    }

    public function reject(Envelope $envelope): void
    {
        $this->ack($envelope);
    }
}
