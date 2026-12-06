<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Bus;

use Middag\Framework\Bus\Worker\WorkerFactory;
use Middag\Framework\Bus\Worker\WorkerRunOptions;
use Middag\Framework\Logging\ErrorLogFallbackLogger;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Throwable;

/**
 * The task of one queued message (WP-010, rules 6 to 10): a system callback
 * that reads the argument its host passes and nothing else, no request input
 * and no current user. It runs Symfony's Worker over a one-row receiver keyed
 * by the transport name, so the official retry and failure listeners are the
 * only retry and failure logic.
 *
 * It never rethrows, except when the retry or the failure send fails: the
 * exception leaves the Worker before the original is settled, is logged at
 * `critical` and rethrown, so the host keeps the message and redelivers it.
 *
 * @api
 */
final readonly class WpMessengerTask
{
    private LoggerInterface $logger;

    /**
     * @param list<string> $transports the names of the product's host transports
     */
    public function __construct(
        private WorkerFactory $factory,
        private SerializerInterface $serializer,
        ?LoggerInterface $logger,
        private array $transports,
    ) {
        $this->logger = $logger ?? new ErrorLogFallbackLogger();
    }

    /**
     * @param array<array-key, mixed> $argument
     */
    public function __invoke(array $argument): void
    {
        $transport = $argument['transport'] ?? null;

        if (!\is_string($transport) || !\in_array($transport, $this->transports, true) || !$this->wellFormed($argument)) {
            $this->logger->error('A malformed messenger action of transport {transport} was dropped.', [
                'transport' => \is_string($transport) && \in_array($transport, $this->transports, true) ? $transport : '?',
            ]);

            return;
        }

        /** @var array<string, mixed> $argument */
        $receiver = new WpActionReceiver($transport, $this->serializer, $this->logger, static fn (): int => time(), [['args' => $argument, 'dueAt' => 0]]);

        try {
            $this->factory->run([$transport => $receiver], new WorkerRunOptions(messageLimit: 1, stopWhenIdle: true, sleepMicroseconds: 0));
        } catch (Throwable $throwable) {
            $envelope = $receiver->last();

            $this->logger->critical('The retry or failure send of {message_class} on transport {transport} failed; the host keeps the message.', [
                'message_class' => $envelope instanceof Envelope ? $envelope->getMessage()::class : '?',
                'transport' => $transport,
                'retry_count' => $envelope?->last(RedeliveryStamp::class)?->getRetryCount() ?? 0,
                'exception' => $throwable,
            ]);

            throw $throwable;
        }
    }

    /**
     * @param array<array-key, mixed> $argument
     */
    private function wellFormed(array $argument): bool
    {
        if (!\is_string($argument['id'] ?? null) || !\is_string($argument['body'] ?? null) || !\is_array($argument['headers'] ?? null)) {
            return false;
        }

        foreach ($argument['headers'] as $name => $value) {
            if (!\is_string($name) || !\is_string($value)) {
                return false;
            }
        }

        return true;
    }
}
