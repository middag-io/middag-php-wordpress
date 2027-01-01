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

use ArrayObject;
use Middag\Framework\Bus\DeliveryPolicies;
use Middag\Framework\Bus\Enum\OnLost;
use Middag\Framework\Bus\Schedule\QueuedTurns;
use Middag\WordPress\Exception\WpTransportException;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Messenger\Retry\RetryStrategyInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\ErrorDetailsStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Throwable;

/**
 * The way from a host delivery to the plugin's failure table (WP-010,
 * rules 8.3 and 13), for what Symfony's failure listener never sees: a
 * delivery that cannot be decoded, one of a transport the plugin no longer
 * declares, and one past the redelivery cap. Nothing it is given is dropped:
 * a decodable message is sent with an `ErrorDetailsStamp`, anything else is
 * kept verbatim; when the table refuses it, it throws, so the host keeps the
 * delivery.
 *
 * @internal
 */
final readonly class WpFailureRoute
{
    /** Why a lost delivery is in the failure table after the last attempt of its type. */
    public const string LAST_LOST = 'the last delivery was lost, the work may have run, and its type has no other attempt';

    /** Why a lost delivery of a type that holds is in the failure table. */
    public const string HELD = 'the delivery was lost, the work may have run, and its type waits for a person';

    /** The same, when nothing says that the plugin took it. */
    public const string HELD_NOT_SEEN = 'the delivery was lost, nothing says that the work began, and its type waits for a person';

    /**
     * @param ServiceLocator<WpFailureTransport>          $failures   the failure transport of each host transport, by host transport name
     * @param ArrayObject<class-string, true>             $told       the types whose lost delivery this process already wrote in the log
     * @param DeliveryPolicies                            $policies   what the application and each type say about a lost delivery
     * @param null|ServiceLocator<RetryStrategyInterface> $strategies the retry strategy of each transport, by its name, which says how many attempts a type has
     * @param null|QueuedTurns                            $turns      the turns of recurring commands: no worker says that a lost delivery goes on, or ended
     */
    public function __construct(private ServiceLocator $failures, private SerializerInterface $serializer, private LoggerInterface $logger, private ArrayObject $told = new ArrayObject(), private DeliveryPolicies $policies = new DeliveryPolicies(), private ?ServiceLocator $strategies = null, private ?QueuedTurns $turns = null) {}

    /**
     * Whether a lost delivery waits for a person instead of running again
     * ({@see DeliveryPolicies}). The type that holds says so in its
     * `#[Delivery]`, or the application says it in its messenger options.
     * One that declares nothing runs again, and the log says so once for each
     * type. A delivery that does not decode has no type: it answers false.
     *
     * @param array<array-key, mixed> $argument the argument of the host action
     * @param bool                    $started  whether the plugin took it: only then the work may have run, and the log says it
     */
    public function holdsWhenLost(string $transport, array $argument, bool $started = true): bool
    {
        try {
            $message = $this->serializer->decode(['body' => $argument['body'] ?? null, 'headers' => $argument['headers'] ?? null])->getMessage();
        } catch (Throwable) {
            return false;
        }

        $policy = $this->policies->of($message);

        if ($policy->onLost === OnLost::Hold) {
            return true;
        }

        // Each run of the queue is another process here, so "once" is also the first
        // time that this message is lost: the first copy, or the first lease.
        $before = \is_int($argument['redelivery'] ?? null) ? $argument['redelivery'] : 0;

        if ($started && !$policy->onLostDeclared && $before <= (isset($argument['lease']) ? 1 : 0) && !isset($this->told[$message::class])) {
            $this->told[$message::class] = true;
            $this->logger->warning('A delivery of {message_class} on transport {transport} was lost and runs again; the work may have run. The type does not declare what to do: add #[Delivery] with OnLost::Repeat or OnLost::Hold.', ['message_class' => $message::class, 'transport' => $transport]);
        }

        return false;
    }

    /**
     * What comes after a lost delivery. It is a failed attempt like any other,
     * so the retry strategy of the transport says whether there is another one,
     * and after how long, and the message carries the count, which a failure of
     * the handler goes on from.
     *
     * @param array<array-key, mixed> $argument the argument of the host action
     *
     * @return null|array{argument: array<array-key, mixed>, seconds: int}|false the next attempt; false when the type has no other; null when nothing says it, because the delivery does not decode or its transport has no strategy
     */
    public function nextAttempt(string $transport, array $argument): array|false|null
    {
        $strategy = $this->strategies?->has($transport) ? $this->strategies->get($transport) : null;

        if (!$strategy instanceof RetryStrategyInterface) {
            return null;
        }

        try {
            $envelope = $this->serializer->decode(['body' => $argument['body'] ?? null, 'headers' => $argument['headers'] ?? null]);
            $lost = new WpTransportException(self::LAST_LOST);

            if (!$strategy->isRetryable($envelope, $lost)) {
                return false;
            }

            $seconds = (int) ceil($strategy->getWaitingTime($envelope, $lost) / 1000);
            // One stamp, whatever the number of losses: the copy has little room.
            $next = $this->serializer->encode($envelope->withoutAll(RedeliveryStamp::class)->with(new RedeliveryStamp(RedeliveryStamp::getRetryCountFromEnvelope($envelope) + 1)));
        } catch (Throwable) {
            return null;
        }

        $this->turns?->goesOn($envelope, $seconds);

        return ['argument' => ['body' => $next['body'], 'headers' => ($next['headers'] ?? []) + $argument['headers']] + $argument, 'seconds' => $seconds];
    }

    /**
     * Sends the message of a delivery to the failure table: decoded, with
     * the stamps Symfony's failure listener writes (`SentToFailureTransportStamp`,
     * `ErrorDetailsStamp`, a zero `DelayStamp` and `RedeliveryStamp`), so
     * `messenger:failed:*` see it at once; kept verbatim when it does not
     * decode.
     *
     * @param array<array-key, mixed> $argument the argument of the host action
     *
     * @throws WpTransportException when the plugin has no failure table or the table refuses the row
     */
    public function giveUp(string $transport, array $argument, string $reason): void
    {
        $failure = $this->failureOf($transport);

        try {
            $envelope = $this->serializer->decode(['body' => $argument['body'] ?? null, 'headers' => $argument['headers'] ?? null]);
        } catch (Throwable $throwable) {
            $this->keep($failure, $transport, $argument, $reason . ' (' . $throwable::class . ')');

            return;
        }

        // As Symfony's failure listener does: no delay and no retry count
        // carried into the table, so show, retry and remove see it at once.
        $failure->send($envelope->withoutAll(ErrorDetailsStamp::class)->with(
            new ErrorDetailsStamp(WpTransportException::class, 0, $reason),
            new SentToFailureTransportStamp($transport),
            new DelayStamp(0),
            new RedeliveryStamp(0),
        ));
        $this->turns?->ended($envelope, $transport);
        $this->logger->error('A message of transport {transport} went to the failure table: {reason}.', ['transport' => $transport, 'reason' => $reason, 'message_class' => $envelope->getMessage()::class]);
    }

    /**
     * Keeps a delivery that cannot be decoded, verbatim: its body and string
     * headers as they were read, with the reason header. Symfony's commands
     * cannot rebuild it, so they skip it; a delivery that decodes goes through
     * {@see giveUp()} instead, with the stamps the commands read.
     *
     * @param array<array-key, mixed> $argument the argument of the host action
     *
     * @throws WpTransportException when the plugin has no failure table or the table refuses the row
     */
    public function keepUndecodable(string $transport, array $argument, string $reason): void
    {
        $this->keep($this->failureOf($transport), $transport, $argument, $reason);
    }

    /**
     * @param array<array-key, mixed> $argument
     */
    private function keep(WpFailureTransport $failure, string $transport, array $argument, string $reason): void
    {
        $body = \is_string($argument['body'] ?? null) ? $argument['body'] : (string) wp_json_encode($argument);
        $headers = \is_array($argument['headers'] ?? null) ? $argument['headers'] : [];

        $failure->keepUndecodable($body, $headers, $transport, $reason);
        $this->logger->error('An undecodable message of transport {transport} was kept in the failure table: {reason}.', ['transport' => $transport, 'reason' => $reason]);
    }

    /**
     * The failure transport of a host transport; a transport the plugin no
     * longer declares uses the plugin's table through any host transport.
     */
    private function failureOf(string $transport): WpFailureTransport
    {
        $names = array_keys($this->failures->getProvidedServices());
        $name = \in_array($transport, $names, true) ? $transport : ($names[0] ?? null);

        if ($name === null) {
            throw new WpTransportException(sprintf('A message of transport "%s" cannot reach a failure table: the plugin declares no host transport.', $transport));
        }

        return $this->failures->get($name);
    }
}
