<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Bus;

use Closure;
use Middag\Framework\Bus\Worker\WorkerFactory;
use Middag\Framework\Bus\Worker\WorkerRunOptions;
use Middag\WordPress\Exception\WordPressConfigurationException;
use Middag\WordPress\Exception\WpTransportException;
use Middag\WordPress\Logging\TraceFormatter;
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
 * exception leaves the Worker before the original is settled and is logged at
 * `critical`, and the task throws, so the host keeps the message and redelivers
 * it. Action Scheduler writes the text of what a task throws in the log of the
 * action, which its screen shows, so the task throws a fixed message with a
 * reference to the `critical` line and never the exception itself.
 *
 * @internal built by the bootstrap; its transport list comes from {@see DependencyInjection\WpMessengerPass}
 */
final readonly class WpMessengerTask
{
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
        private LoggerInterface $logger,
        ?array $transports,
        private WpFailureRoute $failures,
    ) {
        if ($transports === null) {
            throw new WordPressConfigurationException('The messenger task has no transport list: WpMessengerPass did not run, so no queued message could be told apart from a stray one.');
        }

        $this->transports = $transports;
    }

    /**
     * @param array<array-key, mixed> $argument
     * @param null|Closure(int): void $moreTime asks the host for at least so many seconds from now, for work that outlives the failure period
     */
    public function __invoke(array $argument, ?Closure $moreTime = null): void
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
        $receiver = new WpActionReceiver($transport, $this->serializer, $this->logger, static fn (): int => time(), [['args' => $argument, 'dueAt' => 0]], $this->failures, $moreTime);

        try {
            $this->factory->run([$transport => $receiver], new WorkerRunOptions(messageLimit: 1, stopWhenIdle: true, sleepMicroseconds: 0));
        } catch (Throwable $throwable) {
            $envelope = $receiver->last();
            $reference = bin2hex(random_bytes(6));
            // The detail is part of the message, not an `exception` of the
            // context: the container's logger removes the known secrets of a
            // message, and would write the text of an exception as it is.
            $this->logger->critical('The retry or failure send of {message_class} on transport {transport} failed, reference {reference}; the host keeps the message. ' . self::detail($throwable), [
                'message_class' => $envelope instanceof Envelope ? $envelope->getMessage()::class : '?',
                'transport' => $transport,
                'retry_count' => $envelope?->last(RedeliveryStamp::class)?->getRetryCount() ?? 0,
                'reference' => $reference,
            ]);

            throw new WpTransportException(sprintf(
                'The retry or failure send of a message of transport %s failed (%s). The detail is in the log, under the reference %s.',
                $transport,
                get_debug_type($throwable),
                $reference,
            ));
        }
    }

    /**
     * The class, the text and the place of the exception, and its trace and
     * previous ones with no argument values.
     */
    private static function detail(Throwable $throwable): string
    {
        return mb_scrub(sprintf(
            "%s: %s in %s(%d)\n%s",
            $throwable::class,
            $throwable->getMessage(),
            $throwable->getFile(),
            $throwable->getLine(),
            TraceFormatter::format($throwable),
        ), 'UTF-8');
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
