<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Bus;

use Middag\Framework\Bus\Command\CommandSerializer;
use Middag\Framework\Bus\Conformance\HostReceiverConformanceTestCase;
use Middag\WordPress\Bus\WpActionReceiver;
use Middag\WordPress\Tests\Bus\Fixture\ActionQueue;
use Middag\WordPress\Tests\Bus\Fixture\RecordingLogger;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Transport\TransportInterface;

/**
 * WP-010, rule 9, through the framework's host receiver kit: the receiver of
 * a delivery yields each due, decodable row once, and removes and logs an
 * undecodable one with the transport name.
 *
 * @internal
 */
#[CoversClass(WpActionReceiver::class)]
final class WpHostReceiverConformanceTest extends HostReceiverConformanceTestCase
{
    private ActionQueue $queue;

    private RecordingLogger $logger;

    protected function createReceiver(): TransportInterface
    {
        $this->logger = new RecordingLogger();
        // One frozen second for the whole test: a real clock could cross a
        // second between the send and the read, and the kit never waits.
        $now = time();
        $this->queue = new ActionQueue($this->transportName(), new CommandSerializer(), $this->logger, static fn (): int => $now);

        return $this->queue;
    }

    protected function enqueue(Envelope $envelope, int $delayMs = 0): void
    {
        $this->queue->send($delayMs > 0 ? $envelope->with(new DelayStamp($delayMs)) : $envelope);
    }

    protected function pendingCount(): int
    {
        return \count($this->queue->rows);
    }

    protected function insertUndecodableRow(): void
    {
        $this->queue->insert(['id' => 'poison', 'origin' => 'action-scheduler', 'body' => '{', 'headers' => ['type' => 'Nope'], 'transport' => $this->transportName(), 'redelivery' => 0]);
    }

    protected function loggedMessages(): array
    {
        return $this->logger->lines('error');
    }

    protected function transportName(): string
    {
        return 'async';
    }
}
