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
use Middag\WordPress\Exception\WpTransportException;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Messenger\Transport\Receiver\ListableReceiverInterface;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Symfony\Component\Messenger\Transport\TransportInterface;
use Throwable;
use wpdb;

/**
 * The durable failure transport of WordPress (WP-010, rules 15 to 17): one
 * row per failed message in the product's table, read by Symfony's
 * `messenger:failed:*` commands.
 *
 * **One runner per message.** `get()` takes the oldest free row with one
 * conditional `UPDATE` (a claim token and an expiry), and so does every row
 * that `find()` and `all()` return on a {@see claiming()} copy, the one the
 * retry command reads. A row another runner holds is not returned until its
 * claim expires ({@see CLAIM_SECONDS}), so two concurrent retries never run
 * the same message within one claim. The claim is not renewed while a handler
 * runs: a retried handler that runs longer than {@see CLAIM_SECONDS} can be
 * claimed and run again. `ack()` and `reject()` delete the row, under the token
 * when this instance holds the claim. A listing that only shows rows takes no
 * claim.
 *
 * @api
 */
final class WpFailureTransport implements TransportInterface, ListableReceiverInterface
{
    public const int CLAIM_SECONDS = 300;

    /** @var array<int, string> the claim token of each row this instance holds */
    private array $claims = [];

    /** @var Closure(): int */
    private readonly Closure $clock;

    /**
     * @param null|Closure(): int $clock
     */
    public function __construct(
        private readonly wpdb $wpdb,
        private readonly string $table,
        private readonly SerializerInterface $serializer,
        private readonly LoggerInterface $logger,
        private readonly bool $claiming = false,
        ?Closure $clock = null,
    ) {
        WpFailureTable::assertName($table);
        $this->clock = $clock ?? static fn (): int => time();
    }

    /**
     * A copy whose `find()` and `all()` claim each row they return.
     */
    public function claiming(): self
    {
        return new self($this->wpdb, $this->table, $this->serializer, $this->logger, true, $this->clock);
    }

    public function send(Envelope $envelope): Envelope
    {
        $encoded = $this->serializer->encode($envelope);
        WpUserId::assertTransportable($envelope);

        $headers = wp_json_encode($encoded['headers'] ?? []);
        $body = $encoded['body'] ?? null;

        if (!\is_string($body) || !\is_string($headers)) {
            throw new WpTransportException('The failure transport could not encode the message.');
        }

        $inserted = $this->wpdb->insert($this->tableName(), [
            'body' => $body,
            'headers' => $headers,
            'transport' => substr($envelope->last(SentToFailureTransportStamp::class)?->getOriginalReceiverName() ?? '', 0, 100),
            'created_gmt' => gmdate('Y-m-d H:i:s', ($this->clock)()),
        ], ['%s', '%s', '%s', '%s']);

        if ($inserted !== 1) {
            throw new WpTransportException(sprintf('The failure table "%s" refused the message %s.', $this->table, $envelope->getMessage()::class));
        }

        return $envelope->withoutAll(TransportMessageIdStamp::class)->with(new TransportMessageIdStamp((string) $this->wpdb->insert_id));
    }

    /**
     * The oldest free row, claimed.
     *
     * @return list<Envelope>
     */
    public function get(): iterable
    {
        foreach ($this->ids(null) as $id) {
            $envelope = $this->claim($id) ? $this->load($id) : null;

            if ($envelope instanceof Envelope) {
                return [$envelope];
            }
        }

        return [];
    }

    public function ack(Envelope $envelope): void
    {
        $this->delete($envelope);
    }

    public function reject(Envelope $envelope): void
    {
        $this->delete($envelope);
    }

    /**
     * @return list<Envelope>
     */
    public function all(?int $limit = null): iterable
    {
        $envelopes = [];

        foreach ($this->ids(null) as $id) {
            if ($limit !== null && \count($envelopes) >= $limit) {
                break;
            }

            if ($this->claiming && !$this->claim($id)) {
                continue;
            }

            $envelope = $this->load($id);

            if ($envelope instanceof Envelope) {
                $envelopes[] = $envelope;
            }
        }

        return $envelopes;
    }

    public function find(mixed $id): ?Envelope
    {
        if (!is_numeric($id) || (int) $id < 1) {
            return null;
        }

        if ($this->claiming && !$this->claim((int) $id)) {
            return null;
        }

        return $this->load((int) $id);
    }

    private function tableName(): string
    {
        return WpFailureTable::name($this->wpdb, $this->table);
    }

    /**
     * The row ids in id order.
     *
     * @return list<int>
     */
    private function ids(?int $limit): array
    {
        $sql = 'SELECT id FROM ' . $this->tableName() . ' ORDER BY id ASC';
        $ids = $this->wpdb->get_col($limit === null ? $sql : $sql . ' LIMIT ' . $limit);

        return array_values(array_map(intval(...), $ids));
    }

    /**
     * Takes the row for this instance with one conditional update: only a
     * free row, or one whose claim expired, changes.
     */
    private function claim(int $id): bool
    {
        $now = ($this->clock)();
        $token = bin2hex(random_bytes(16));
        $updated = $this->wpdb->query($this->wpdb->prepare(
            'UPDATE ' . $this->tableName() . ' SET claim_token = %s, claimed_until = %d WHERE id = %d AND claimed_until < %d',
            $token,
            $now + self::CLAIM_SECONDS,
            $id,
            $now,
        ));

        if ($updated !== 1) {
            return false;
        }

        $this->claims[$id] = $token;

        return true;
    }

    private function load(int $id): ?Envelope
    {
        $row = $this->wpdb->get_row($this->wpdb->prepare('SELECT id, body, headers FROM ' . $this->tableName() . ' WHERE id = %d', $id), ARRAY_A);

        if (!\is_array($row)) {
            return null;
        }

        try {
            $headers = json_decode((string) $row['headers'], true, 32, JSON_THROW_ON_ERROR);
            $envelope = $this->serializer->decode(['body' => $row['body'], 'headers' => \is_array($headers) ? $headers : null]);
        } catch (Throwable $throwable) {
            $this->logger->error('The failed message {id} of table {table} cannot be decoded and is skipped.', ['id' => $id, 'table' => $this->table, 'exception_class' => $throwable::class]);

            return null;
        }

        return $envelope->with(new TransportMessageIdStamp((string) $id));
    }

    private function delete(Envelope $envelope): void
    {
        $id = (int) $envelope->last(TransportMessageIdStamp::class)?->getId();

        if ($id < 1) {
            return;
        }

        $where = ['id' => $id];
        $formats = ['%d'];

        if (isset($this->claims[$id])) {
            $where['claim_token'] = $this->claims[$id];
            $formats[] = '%s';
            unset($this->claims[$id]);
        }

        if ($this->wpdb->delete($this->tableName(), $where, $formats) === false) {
            throw new WpTransportException(sprintf('The failure table "%s" could not delete the message %d.', $this->table, $id));
        }
    }
}
