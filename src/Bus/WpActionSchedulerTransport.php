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

use Middag\WordPress\Exception\WpTransportException;
use Middag\WordPress\Support\ActionSchedulerSupport;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Symfony\Component\Messenger\Transport\TransportInterface;

/**
 * The host transport of WordPress (WP-010, rules 2 to 5): `send()` schedules
 * one Action Scheduler action, or a WP-Cron single event with its lease when
 * Action Scheduler is not loaded. The receiving side is inert: the host
 * pushes each action to the hook, where {@see WpMessengerHooks} runs it.
 *
 * The one argument of an action is
 * `array{id: string, origin: string, body: string, headers: array<string, string>, transport: string, redelivery: int}`,
 * written by the serializer of the transport (`CommandSerializer`), plus
 * `supersedes: int` on a redelivery copy ({@see WpRedelivery}). Its JSON takes
 * at most the 8000 characters Action Scheduler stores less
 * {@see WpRedelivery::COPY_RESERVE}, so a copy always fits.
 *
 * @api
 */
final readonly class WpActionSchedulerTransport implements TransportInterface
{
    public const string ORIGIN_ACTION_SCHEDULER = 'action-scheduler';

    public const string ORIGIN_WP_CRON = 'wp-cron';

    /** Action Scheduler's `extended_args` column. */
    public const int MAX_ARGUMENT_LENGTH = 8000;

    /**
     * @internal built by {@see WpActionSchedulerTransportFactory}; a plugin declares the DSN, never constructs the transport
     *
     * @param null|bool $actionScheduler forces the Action Scheduler path (true) or the WP-Cron fallback (false), for tests
     */
    public function __construct(
        private string $name,
        private string $hook,
        private string $group,
        private SerializerInterface $serializer,
        private ?bool $actionScheduler = null,
    ) {}

    public function send(Envelope $envelope): Envelope
    {
        $encoded = $this->serializer->encode($envelope);
        WpUserId::assertTransportable($envelope);

        $body = $encoded['body'] ?? null;
        $headers = $encoded['headers'] ?? null;

        if (!\is_string($body) || !\is_array($headers)) {
            throw new WpTransportException(sprintf('The serializer of transport "%s" returned no body or headers.', $this->name));
        }

        $argument = [
            'id' => bin2hex(random_bytes(8)),
            'origin' => self::ORIGIN_ACTION_SCHEDULER,
            'body' => $body,
            'headers' => array_map(strval(...), $headers),
            'transport' => $this->name,
            'redelivery' => 0,
        ];

        $delayMs = $envelope->last(DelayStamp::class)?->getDelay() ?? 0;
        $delay = $delayMs > 0 ? (int) ceil($delayMs / 1000) : 0;

        if ($this->actionScheduler ?? ActionSchedulerRequirement::isLoaded()) {
            $this->assertLength($argument, $envelope);

            if (!ActionSchedulerSupport::isInitialized()) {
                throw new WpTransportException(sprintf('Transport "%s" cannot send %s before Action Scheduler is initialised on init.', $this->name, $envelope->getMessage()::class));
            }

            $id = $delay > 0
                ? ActionSchedulerSupport::scheduleSingle(time() + $delay, $this->hook, [$argument], $this->group)
                : ActionSchedulerSupport::enqueueAsync($this->hook, [$argument], $this->group);

            return $envelope->with(new TransportMessageIdStamp($id));
        }

        $argument['origin'] = self::ORIGIN_WP_CRON;
        $this->assertLength(WpCronLease::leaseOf($argument, false), $envelope);
        $this->scheduleOnWpCron($argument, $delay);

        return $envelope->with(new TransportMessageIdStamp($argument['id']));
    }

    /**
     * @return array{}
     */
    public function get(): iterable
    {
        return [];
    }

    public function ack(Envelope $envelope): void {}

    public function reject(Envelope $envelope): void {}

    /**
     * The event and, in the same call, its lease (WP-010, rule 3.5).
     *
     * @param array<string, mixed> $argument
     */
    private function scheduleOnWpCron(array $argument, int $delay): void
    {
        $at = time() + $delay;
        $scheduled = wp_schedule_single_event($at, $this->hook, [$argument], true);

        if (is_wp_error($scheduled)) {
            throw new WpTransportException(sprintf('WP-Cron refused the message of transport "%s".', $this->name));
        }

        $lease = WpCronLease::leaseOf($argument, false);
        $leased = wp_schedule_single_event($at + WpRedelivery::leaseDelay(0), $this->hook, [$lease], true);

        if (is_wp_error($leased)) {
            wp_unschedule_event($at, $this->hook, [$argument]);

            throw new WpTransportException(sprintf('WP-Cron refused the lease of a message of transport "%s"; the message was not scheduled.', $this->name));
        }
    }

    /**
     * @param array<string, mixed> $argument
     */
    private function assertLength(array $argument, Envelope $envelope): void
    {
        $length = \strlen((string) wp_json_encode([$argument]));

        if ($length > self::MAX_ARGUMENT_LENGTH - WpRedelivery::COPY_RESERVE) {
            throw new WpTransportException(sprintf('%s encodes to %d characters, above the %d a message may take: Action Scheduler stores %d, and a redelivery adds up to %d.', $envelope->getMessage()::class, $length, self::MAX_ARGUMENT_LENGTH - WpRedelivery::COPY_RESERVE, self::MAX_ARGUMENT_LENGTH, WpRedelivery::COPY_RESERVE));
        }
    }
}
