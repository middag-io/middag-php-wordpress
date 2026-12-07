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
use Middag\WordPress\Exception\WordPressConfigurationException;
use Middag\WordPress\Support\ActionSchedulerSupport;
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
 * A delivery it cannot run, malformed, of a transport the plugin no longer
 * declares or undecodable, goes to the plugin's failure table through
 * {@see WpFailureRoute} (rule 8.3): decoded with the failure stamps when its
 * body decodes, verbatim otherwise. None is dropped.
 *
 * It never rethrows, except when the retry or the failure send fails: the
 * exception leaves the Worker before the original is settled, is logged at
 * `critical` and rethrown, so the host keeps the message and redelivers it.
 *
 * @internal built by the bootstrap; its transport list comes from {@see DependencyInjection\WpMessengerPass}
 */
final readonly class WpMessengerTask
{
    private LoggerInterface $logger;

    /** @var list<string> */
    private array $transports;

    /**
     * @param null|list<string> $transports the names of the plugin's host transports; null until the messenger pass sets them
     *
     * @throws WordPressConfigurationException when the messenger pass never set the transports
     */
    public function __construct(
        private WorkerFactory $factory,
        private SerializerInterface $serializer,
        ?LoggerInterface $logger,
        ?array $transports,
        private WpFailureRoute $failures,
    ) {
        if ($transports === null) {
            throw new WordPressConfigurationException('The messenger task has no transport list: WpMessengerPass did not run, so no queued message could be told apart from a stray one.');
        }

        $this->transports = $transports;
        $this->logger = $logger ?? new ErrorLogFallbackLogger();
    }

    /**
     * @param array<array-key, mixed> $argument
     */
    public function __invoke(array $argument): void
    {
        $transport = $argument['transport'] ?? null;
        $name = \is_string($transport) ? substr($transport, 0, 100) : '?';

        if (!\is_string($transport) || !\in_array($transport, $this->transports, true)) {
            $this->failures->giveUp($name, $argument, 'the plugin declares no host transport of this name');

            return;
        }

        if (!$this->wellFormed($argument)) {
            $this->failures->giveUp($name, $argument, 'malformed action argument');

            return;
        }

        if ($this->replacedAndCompleted($argument)) {
            $this->logger->info('A redelivery copy on transport {transport} is skipped: the action it replaces completed after all.', ['transport' => $transport, 'action_id' => $argument[WpRedelivery::SUPERSEDES]]);

            return;
        }

        /** @var array<string, mixed> $argument */
        $receiver = new WpActionReceiver($transport, $this->serializer, $this->logger, static fn (): int => time(), [['args' => $argument, 'dueAt' => 0]], $this->failures);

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
     * Whether the argument is a redelivery copy of an action that completed
     * after Action Scheduler marked it failed: a run past the failure period
     * that went on ({@see WpRedelivery}).
     *
     * @param array<array-key, mixed> $argument
     */
    private function replacedAndCompleted(array $argument): bool
    {
        $original = $argument[WpRedelivery::SUPERSEDES] ?? null;

        return \is_int($original) && ActionSchedulerSupport::status($original) === 'complete';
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
