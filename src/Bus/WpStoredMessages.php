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
use DateTimeImmutable;
use Generator;
use Middag\Framework\Privacy\Contract\StoredMessagesInterface;
use Middag\Framework\Privacy\StoredMessage;
use Middag\Framework\Privacy\StoredMessagesPlace;
use Middag\Framework\Privacy\StoredMessageState;
use Middag\WordPress\Database\WpDatabaseError;
use Middag\WordPress\Exception\WpTransportException;
use Middag\WordPress\Runtime\WpGlobals;
use Middag\WordPress\Support\ActionSchedulerSupport;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Throwable;

/**
 * The messages of the plugin, for its place of personal data
 * ({@see StoredMessagesPlace}, WP-010, rule 21): the actions of Action Scheduler,
 * the events of WP-Cron and the rows of the failure table, of the current site.
 *
 * Action Scheduler keeps an action that ran, with its whole argument, until its
 * own cleaner removes it, a month later by default. So those are here too. A `failed`
 * one is work that will still run ({@see WpRedelivery}): the work that failed for good
 * is in the failure table, and its action is `canceled`.
 *
 * The queue is read first: a message that fails for good meanwhile is found in the
 * failure table. Reading claims no row.
 *
 * @internal
 */
final readonly class WpStoredMessages implements StoredMessagesInterface
{
    /** The rows of one page. */
    private const int PAGE = 100;

    /**
     * @param null|string $table the failure table, null when the plugin has none
     */
    public function __construct(
        private string $component,
        private ?string $table,
        private SerializerInterface $serializer,
    ) {}

    /**
     * The id of a message begins with the store that has it.
     *
     * @return Generator<int, StoredMessage>
     */
    public function messages(?string $after = null): Generator
    {
        [$store, $id] = [...explode('-', (string) $after, 2), ''];

        if ($store !== 'event' && $store !== 'failed') {
            yield from $this->actions($store === 'action' ? (int) $id : 0);
        }

        if ($store !== 'failed') {
            yield from $this->events($store === 'event' ? $id : '');
        }

        yield from $this->failures($store === 'failed' ? (int) $id : 0);
    }

    /**
     * @return Generator<int, StoredMessage>
     */
    private function actions(int $after): Generator
    {
        do {
            $rows = ActionSchedulerSupport::page(WpMessengerHooks::hookFor($this->component), $this->component, $after, self::PAGE);

            foreach ($rows as $row) {
                $after = $row['id'];
                $arguments = json_decode($row['args'], true);
                $argument = \is_array($arguments) ? reset($arguments) : null;

                yield $this->message('action-' . $row['id'], $argument, $row['at'], match ($row['status']) {
                    'complete', 'canceled' => StoredMessageState::Done,
                    // `failed` too: its delivery was lost, and WpRedelivery runs a copy of it.
                    default => StoredMessageState::Queued,
                }, static fn (): ?bool => ActionSchedulerSupport::forget($row['id']));
            }
        } while (\count($rows) === self::PAGE);
    }

    /**
     * A message and its lease are two events with one id. They are read in the
     * order of the ids, because the time of an event changes with each lease.
     *
     * @return Generator<int, StoredMessage>
     */
    private function events(string $after): Generator
    {
        $hook = WpMessengerHooks::hookFor($this->component);
        $events = [];

        foreach (_get_cron_array() as $timestamp => $hooks) {
            foreach ($hooks[$hook] ?? [] as $key => $event) {
                $argument = $event['args'][0] ?? null;
                $id = \is_array($argument) && \is_string($argument['id'] ?? null) ? $argument['id'] : (string) $key;
                $events[$id] ??= [$argument, (int) $timestamp];
            }
        }

        ksort($events, SORT_STRING);

        foreach ($events as $id => [$argument, $timestamp]) {
            if (strcmp((string) $id, $after) > 0) {
                yield $this->message('event-' . $id, $argument, $timestamp, StoredMessageState::Queued, static fn (): bool => false);
            }
        }
    }

    /**
     * @return Generator<int, StoredMessage>
     */
    private function failures(int $after): Generator
    {
        if ($this->table === null) {
            return;
        }

        $wpdb = WpGlobals::wpdb();
        $table = WpFailureTable::name($wpdb, $this->table);

        do {
            $rows = $wpdb->get_results($wpdb->prepare("SELECT id, body, headers, created_gmt, claimed_until FROM {$table} WHERE id > %d ORDER BY id ASC LIMIT %d", $after, self::PAGE), ARRAY_A);

            if (!\is_array($rows) || $wpdb->last_error !== '') {
                throw new WpTransportException(sprintf('The failure table "%s" did not answer.', $this->table), 0, WpDatabaseError::cause($wpdb));
            }

            foreach ($rows as $row) {
                $after = (int) $row['id'];

                yield $this->message(
                    'failed-' . $row['id'],
                    ['body' => $row['body'], 'headers' => json_decode((string) $row['headers'], true)],
                    (int) strtotime($row['created_gmt'] . ' UTC'),
                    (int) $row['claimed_until'] >= time() ? StoredMessageState::Retrying : StoredMessageState::Failed,
                    fn (): ?bool => $this->removeFailure($table, (int) $row['id']),
                );
            }
        } while (\count($rows) === self::PAGE);
    }

    /**
     * Only a row that no retry holds.
     *
     * @return null|bool false when a retry holds it, and null when it was no longer there
     */
    private function removeFailure(string $table, int $id): ?bool
    {
        $wpdb = WpGlobals::wpdb();
        $sql = $wpdb->prepare("DELETE FROM {$table} WHERE id = %d AND claimed_until < %d", $id, time());
        $removed = \is_string($sql) ? $wpdb->query($sql) : false;

        if ($removed === false) {
            throw new WpTransportException(sprintf('The failure table "%s" could not delete the message %d.', $this->table, $id), 0, WpDatabaseError::cause($wpdb));
        }

        if ($removed === 1) {
            return true;
        }

        $there = $wpdb->get_var($wpdb->prepare("SELECT 1 FROM {$table} WHERE id = %d", $id));

        if ($wpdb->last_error !== '') {
            throw new WpTransportException(sprintf('The failure table "%s" did not answer.', $this->table), 0, WpDatabaseError::cause($wpdb));
        }

        return $there === null ? null : false;
    }

    /**
     * @param Closure(): ?bool $remove
     */
    private function message(string $id, mixed $argument, int $since, StoredMessageState $state, Closure $remove): StoredMessage
    {
        return new StoredMessage($id, $this->open($argument), new DateTimeImmutable('@' . $since), $state, $remove);
    }

    private function open(mixed $argument): ?Envelope
    {
        if (!\is_array($argument) || !\is_string($argument['body'] ?? null) || !\is_array($argument['headers'] ?? null)) {
            return null;
        }

        $headers = [];

        foreach ($argument['headers'] as $name => $value) {
            if (\is_string($name) && \is_string($value)) {
                $headers[$name] = $value;
            }
        }

        try {
            return $this->serializer->decode(['body' => $argument['body'], 'headers' => $headers]);
        } catch (Throwable) {
            return null;
        }
    }
}
