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

use Closure;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Messenger\Transport\Receiver\ReceiverInterface;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Throwable;

/**
 * The receiver of one delivery (WP-010, rule 9): it yields each due,
 * decodable row once, under the transport name the Worker runs it with.
 * An undecodable row is kept verbatim in the plugin's failure table through
 * {@see WpFailureRoute} (rule 8.3), and logged with the transport name and no
 * payload; it throws only when the table refuses the row, so the host keeps
 * the delivery.
 *
 * @internal
 */
final class WpActionReceiver implements ReceiverInterface
{
    private ?Envelope $last = null;

    /**
     * @param Closure(): int                                      $clock
     * @param list<array{args: array<string, mixed>, dueAt: int}> $rows
     */
    public function __construct(private readonly string $transport, private readonly SerializerInterface $serializer, private readonly LoggerInterface $logger, private readonly Closure $clock, private array $rows, private readonly ?WpFailureRoute $failures = null) {}

    /**
     * @return list<Envelope>
     */
    public function get(): iterable
    {
        $now = ($this->clock)();
        $due = [];

        foreach ($this->rows as $key => $row) {
            if ($row['dueAt'] > $now) {
                continue;
            }

            // Dropped by key and reindexed in one step, so the queue stays a list.
            $this->rows = array_values(array_filter(
                $this->rows,
                static fn (int|string $index): bool => $index !== $key,
                \ARRAY_FILTER_USE_KEY,
            ));

            try {
                $envelope = $this->serializer->decode(['body' => $row['args']['body'] ?? null, 'headers' => $row['args']['headers'] ?? null]);
            } catch (Throwable $throwable) {
                if (!$this->failures instanceof WpFailureRoute) {
                    $this->logger->error('An undecodable message of transport {transport} was removed.', ['transport' => $this->transport, 'exception_class' => $throwable::class]);

                    continue;
                }

                $this->failures->keepUndecodable($this->transport, $row['args'], 'undecodable (' . $throwable::class . ')');

                continue;
            }

            $id = $row['args']['id'] ?? null;
            $due[] = $this->last = $envelope->with(new TransportMessageIdStamp(\is_string($id) ? $id : (string) $key));
        }

        return $due;
    }

    /** The row left the receiver when it was yielded; the host completes the action. */
    public function ack(Envelope $envelope): void {}

    /** The row left the receiver when it was yielded; the host completes the action. */
    public function reject(Envelope $envelope): void {}

    /**
     * The last envelope yielded, for the task's log line.
     */
    public function last(): ?Envelope
    {
        return $this->last;
    }
}
