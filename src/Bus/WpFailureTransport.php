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
use Middag\WordPress\Database\WpDatabaseError;
use Middag\WordPress\Exception\WpTransportException;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Messenger\Transport\Receiver\KeepaliveReceiverInterface;
use Symfony\Component\Messenger\Transport\Receiver\ListableReceiverInterface;
use Symfony\Component\Messenger\Transport\Receiver\MessageCountAwareInterface;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Symfony\Component\Messenger\Transport\TransportInterface;
use Throwable;
use wpdb;

/**
 * The durable failure transport of WordPress (WP-010, rules 15 to 17): one
 * row per failed message in the plugin's table, read by Symfony's
 * `messenger:failed:*` commands.
 *
 * **One runner per message.** `get()`, `find()` and `all()` take each row
 * they return with one conditional `UPDATE` (a claim token and an expiry), so
 * the instance the factory gives the failure transport locator, the one every
 * `messenger:failed:*` command reads, claims what it reads. A row another
 * runner holds is not returned until its claim expires ({@see CLAIM_SECONDS}),
 * so two concurrent retries of the same id never run its handler twice
 * within one claim. The claim is renewed only when the work asks for more time
 * ({@see keepalive()}): a retried handler that runs longer than the claim and
 * asks for nothing can be claimed and run again. `ack()` and `reject()` delete the row under the token; the claims an
 * instance still holds when it is destroyed (a `show` that only listed rows)
 * are released then, and a process that dies leaves them to expire. While a
 * retry holds a row, a concurrent `show` does not list it.
 *
 * **Delay.** A message sent with a `DelayStamp` (a retry of a failed message
 * that failed again) is stored with its `available_at` and is not returned by
 * `get()` or `all()` before it; `find()` reads any row by id, as Symfony's
 * Doctrine transport does.
 *
 * @api
 */
final class WpFailureTransport implements TransportInterface, KeepaliveReceiverInterface, ListableReceiverInterface, MessageCountAwareInterface
{
    public const int CLAIM_SECONDS = 300;

    /** The header of a row kept verbatim because it could not be decoded (WP-010, rule 8.3). */
    public const string UNDECODABLE_HEADER = 'X-Middag-Undecodable';

    /** @var array<int, string> the claim token of each row this instance holds */
    private array $claims = [];

    /** @var Closure(): int */
    private readonly Closure $clock;

    /**
     * @internal built by {@see WpFailureTransportFactory}; `$clock` is for tests
     *
     * @param null|Closure(): int $clock
     */
    public function __construct(
        private readonly wpdb $wpdb,
        private readonly string $table,
        private readonly SerializerInterface $serializer,
        private readonly LoggerInterface $logger,
        ?Closure $clock = null,
    ) {
        WpFailureTable::assertName($table);
        $this->clock = $clock ?? static fn (): int => time();
    }

    /**
     * Releases the claims of rows this instance read and never settled.
     */
    public function __destruct()
    {
        if ($this->claims === []) {
            return;
        }

        // A destructor never throws and never prints: a claim it cannot
        // release expires on its own.
        $suppressed = $this->wpdb->suppress_errors(true);

        try {
            foreach ($this->claims as $id => $token) {
                $this->wpdb->update($this->tableName(), ['claimed_until' => 0, 'claim_token' => ''], ['id' => $id, 'claim_token' => $token], ['%d', '%s'], ['%d', '%s']);
            }
        } catch (Throwable) {
            // The claim expires after CLAIM_SECONDS.
        } finally {
            $this->wpdb->suppress_errors($suppressed);
            $this->claims = [];
        }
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
            'available_at' => ($this->clock)() + $this->delaySeconds($envelope),
        ], ['%s', '%s', '%s', '%s', '%d']);

        if ($inserted !== 1) {
            throw new WpTransportException(sprintf('The failure table "%s" refused the message %s.', $this->table, $envelope->getMessage()::class));
        }

        return $envelope->withoutAll(TransportMessageIdStamp::class)->with(new TransportMessageIdStamp((string) $this->wpdb->insert_id));
    }

    /**
     * Keeps a delivery that cannot be decoded, verbatim, so it is never
     * dropped (WP-010, rule 8.3): its body and string headers as they were
     * read, with {@see UNDECODABLE_HEADER} naming the reason. Symfony's
     * commands cannot rebuild it, so they skip it with a log line; it stays in
     * the table for an operator.
     *
     * @internal
     *
     * @param array<array-key, mixed> $headers
     *
     * @throws WpTransportException when the table refuses the row
     */
    public function keepUndecodable(string $body, array $headers, string $transport, string $reason): void
    {
        $kept = [];

        foreach ($headers as $name => $value) {
            if (\is_string($name) && \is_string($value)) {
                $kept[$name] = $value;
            }
        }

        $kept[self::UNDECODABLE_HEADER] = $reason;
        $encoded = wp_json_encode($kept);
        $now = ($this->clock)();

        $inserted = \is_string($encoded) ? $this->wpdb->insert($this->tableName(), [
            'body' => $body,
            'headers' => $encoded,
            'transport' => substr($transport, 0, 100),
            'created_gmt' => gmdate('Y-m-d H:i:s', $now),
            'available_at' => $now,
        ], ['%s', '%s', '%s', '%s', '%d']) : false;

        if ($inserted !== 1) {
            throw new WpTransportException(sprintf('The failure table "%s" refused an undecodable message of transport "%s".', $this->table, $transport));
        }
    }

    /**
     * The oldest free row, claimed.
     *
     * @return list<Envelope>
     */
    public function get(): iterable
    {
        foreach ($this->availableIds() as $id) {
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

        foreach ($this->availableIds() as $id) {
            if ($limit !== null && \count($envelopes) >= $limit) {
                break;
            }

            if (!$this->claim($id)) {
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

        if (!$this->claim((int) $id)) {
            return null;
        }

        return $this->load((int) $id);
    }

    /**
     * The rows `all()` can read: available, and free or claimed by this
     * instance. A row another runner holds is left out, as Symfony's
     * Doctrine transport leaves out a message being delivered.
     */
    public function getMessageCount(): int
    {
        $now = ($this->clock)();
        $own = array_values($this->claims);
        $mine = $own === [] ? '' : ' OR claim_token IN (' . implode(', ', array_fill(0, \count($own), '%s')) . ')';

        $count = $this->wpdb->get_var($this->wpdb->prepare(
            'SELECT COUNT(id) FROM ' . $this->tableName() . ' WHERE available_at <= %d AND (claimed_until < %d' . $mine . ')',
            $now,
            $now,
            ...$own,
        ));
        $this->assertAnswered();

        return (int) $count;
    }

    /**
     * The retried work asks for more time: the claim of its row lasts at least
     * `$seconds` from now. It never gets shorter, and a row another retry took
     * is left alone.
     */
    public function keepalive(Envelope $envelope, ?int $seconds = null): void
    {
        $id = $envelope->last(TransportMessageIdStamp::class)?->getId();

        if (!\is_scalar($id) || !isset($this->claims[(int) $id])) {
            return;
        }

        $until = ($this->clock)() + ($seconds ?? self::CLAIM_SECONDS);
        $sql = $this->wpdb->prepare(
            'UPDATE ' . $this->tableName() . ' SET claimed_until = %d WHERE id = %d AND claim_token = %s AND claimed_until < %d',
            $until,
            (int) $id,
            $this->claims[(int) $id],
            $until,
        );

        // prepare() answers null when it refuses the query; query() never sees it.
        $moved = \is_string($sql) ? $this->wpdb->query($sql) : false;

        // The work goes on: an exception here would stop it in the middle.
        if ($moved === false) {
            $this->logger->warning('A message of the failure table {table} asked for more time and its claim could not be moved; it may run twice.', ['table' => $this->table, 'id' => (int) $id, 'exception' => WpDatabaseError::cause($this->wpdb)]);
        }
    }

    /**
     * A table out of reach is an error, and not an empty one: whoever asks what
     * failed would read that nothing did.
     *
     * @throws WpTransportException when the last statement failed
     */
    private function assertAnswered(): void
    {
        if ($this->wpdb->last_error !== '') {
            throw new WpTransportException(sprintf('The failure table "%s" did not answer.', $this->table), 0, WpDatabaseError::cause($this->wpdb));
        }
    }

    private function tableName(): string
    {
        return WpFailureTable::name($this->wpdb, $this->table);
    }

    /**
     * The ids of the rows whose `available_at` has passed, in id order.
     *
     * @return list<int>
     */
    private function availableIds(): array
    {
        $ids = $this->wpdb->get_col($this->wpdb->prepare('SELECT id FROM ' . $this->tableName() . ' WHERE available_at <= %d ORDER BY id ASC', ($this->clock)()));
        $this->assertAnswered();

        return array_values(array_map(intval(...), $ids));
    }

    private function delaySeconds(Envelope $envelope): int
    {
        $delayMs = $envelope->last(DelayStamp::class)?->getDelay() ?? 0;

        return $delayMs > 0 ? (int) ceil($delayMs / 1000) : 0;
    }

    /**
     * Takes the row for this instance with one conditional update: only a
     * free row or one whose claim expired changes. A row this instance
     * already holds is read again while its claim lasts.
     */
    private function claim(int $id): bool
    {
        $now = ($this->clock)();

        if (isset($this->claims[$id])) {
            // Read again: the claim holds while its token is still the row's and unexpired.
            $held = $this->wpdb->get_var($this->wpdb->prepare(
                'SELECT id FROM ' . $this->tableName() . ' WHERE id = %d AND claim_token = %s AND claimed_until >= %d',
                $id,
                $this->claims[$id],
                $now,
            )) !== null;
            $this->assertAnswered();

            return $held;
        }

        $token = bin2hex(random_bytes(16));
        $sql = $this->wpdb->prepare(
            'UPDATE ' . $this->tableName() . ' SET claim_token = %s, claimed_until = %d WHERE id = %d AND claimed_until < %d',
            $token,
            $now + self::CLAIM_SECONDS,
            $id,
            $now,
        );

        // prepare() answers null when it refuses the query; query() never sees it.
        $updated = \is_string($sql) ? $this->wpdb->query($sql) : false;
        $this->assertAnswered();

        if ($updated !== 1) {
            return false;
        }

        $this->claims[$id] = $token;

        return true;
    }

    private function load(int $id): ?Envelope
    {
        $row = $this->wpdb->get_row($this->wpdb->prepare('SELECT id, body, headers FROM ' . $this->tableName() . ' WHERE id = %d', $id), ARRAY_A);
        $this->assertAnswered();

        if (!\is_array($row)) {
            return null;
        }

        try {
            $headers = json_decode((string) $row['headers'], true, 32, JSON_THROW_ON_ERROR);

            // The row comes back from the database as strings keyed by column;
            // the serializer takes a string body and string headers keyed by name.
            $encoded = ['body' => (string) $row['body']];

            if (\is_array($headers)) {
                foreach ($headers as $name => $value) {
                    $encoded['headers'][(string) $name] = (string) $value;
                }
            }

            $envelope = $this->serializer->decode($encoded);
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
