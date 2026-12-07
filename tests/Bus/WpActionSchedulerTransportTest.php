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
use Middag\Framework\Bus\Conformance\ConformanceCommand;
use Middag\Framework\Bus\Context\UserContextStamp;
use Middag\Framework\Exception\MiddagInfrastructureException;
use Middag\WordPress\Bus\WpActionSchedulerTransport;
use Middag\WordPress\Bus\WpCronLease;
use Middag\WordPress\Bus\WpRedelivery;
use Middag\WordPress\Bus\WpUserId;
use Middag\WordPress\Exception\WpTransportException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;

/**
 * WP-010, rules 2, 3 and 11, the parts that need no Action Scheduler; the
 * Action Scheduler path runs against the real package in
 * `Integration\Bus\WpActionSchedulerTransportIntegrationTest`.
 *
 * @internal
 */
#[CoversClass(WpActionSchedulerTransport::class)]
#[CoversClass(WpUserId::class)]
final class WpActionSchedulerTransportTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['__wp_test_cron'] = [];
        $GLOBALS['__wp_test_scheduled_events'] = [];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__wp_test_cron'], $GLOBALS['__wp_test_scheduled_events'], $GLOBALS['__wp_test_unscheduled_events']);
    }

    #[Test]
    public function refusesBeforeInit(): void
    {
        // Action Scheduler's store is not initialised (no ActionScheduler class in the unit suite).
        $this->expectException(WpTransportException::class);
        $this->expectExceptionMessage('before Action Scheduler is initialised');

        $this->transport(true)->send(new Envelope(new ConformanceCommand('x')));
    }

    #[Test]
    public function refusesANonCommand(): void
    {
        $this->expectException(MiddagInfrastructureException::class);

        $this->transport(false)->send(new Envelope(new stdClass()));
    }

    #[Test]
    #[DataProvider('badUserIds')]
    public function refusesABadUserId(int|string $id): void
    {
        try {
            $this->transport(false)->send(new Envelope(new ConformanceCommand('x'), [new UserContextStamp($id)]));
            self::fail('A bad user id must be refused before a schedule.');
        } catch (WpTransportException $wpTransportException) {
            self::assertStringContainsString(ConformanceCommand::class, $wpTransportException->getMessage());
        }

        self::assertSame([], $GLOBALS['__wp_test_scheduled_events'], 'nothing was scheduled');
    }

    /**
     * @return iterable<string, array{int|string}>
     */
    public static function badUserIds(): iterable
    {
        yield 'zero' => [0];

        yield 'negative' => [-1];

        yield 'whitespace' => ['user 1'];

        yield 'a control character' => ["1\n"];

        yield 'a leading dash' => ['-uuid'];

        yield 'too long' => [str_repeat('a', 192)];

        yield 'a path' => ['../../etc'];
    }

    #[Test]
    public function keepsTheUserIdAndItsType(): void
    {
        $transport = $this->transport(false);

        foreach ([42, '550e8400-e29b-41d4-a716-446655440000', '42'] as $id) {
            $GLOBALS['__wp_test_scheduled_events'] = [];
            $transport->send(new Envelope(new ConformanceCommand('x'), [new UserContextStamp($id)]));

            $argument = $GLOBALS['__wp_test_scheduled_events'][0]['args'][0];
            $decoded = (new CommandSerializer())->decode(['body' => $argument['body'], 'headers' => $argument['headers']]);

            self::assertSame($id, $decoded->last(UserContextStamp::class)?->getUserId(), 'int stays int, a string stays a string');
        }
    }

    #[Test]
    public function refusesOversizedArguments(): void
    {
        $this->expectException(WpTransportException::class);
        $this->expectExceptionMessageMatches('/ConformanceCommand encodes to \d+ characters, above the 7936 a message may take/');

        $this->transport(false)->send(new Envelope(new ConformanceCommand(str_repeat('x', 8000))));
    }

    #[Test]
    public function aMessageOfExactlyTheLimitIsAcceptedAndOneCharacterMoreIsRefused(): void
    {
        $limit = WpActionSchedulerTransport::MAX_ARGUMENT_LENGTH - WpRedelivery::COPY_RESERVE;
        self::assertSame(7936, $limit);

        // Without Action Scheduler the transport measures the lease, the
        // largest argument it writes for the message.
        $argument = $this->sentArgument($this->valueOfLength($limit));
        self::assertSame($limit, $this->leaseLength($argument), 'accepted at the limit');

        $this->expectException(WpTransportException::class);
        $this->expectExceptionMessageMatches('/encodes to 7937 characters, above the 7936 a message may take/');

        $this->sentArgument($this->valueOfLength($limit + 1));
    }

    #[Test]
    public function aMessageWithTheUserContextStampIsMeasuredWithIt(): void
    {
        // The framework stamps the dispatching user on send (FW-008): the
        // stamp travels in the headers and counts against the same 7936.
        $limit = WpActionSchedulerTransport::MAX_ARGUMENT_LENGTH - WpRedelivery::COPY_RESERVE;
        $stamp = new UserContextStamp(PHP_INT_MAX);
        $overhead = $this->leaseLength($this->sentArgument('', $stamp)) - $this->leaseLength($this->sentArgument(''));
        self::assertGreaterThan(0, $overhead);
        self::assertLessThan(256, $overhead, 'the stamp of the largest WordPress user id takes a few hundred characters at most');

        $value = $this->valueOfLength($limit - $overhead);
        self::assertSame($limit, $this->leaseLength($this->sentArgument($value, $stamp)), 'accepted at the limit with the stamp');

        $this->expectException(WpTransportException::class);
        $this->expectExceptionMessageMatches('/encodes to 7937 characters, above the 7936 a message may take/');

        $this->sentArgument($value . 'a', $stamp);
    }

    #[Test]
    public function onTheActionSchedulerPathTheLimitIsTheArgumentItself(): void
    {
        $limit = WpActionSchedulerTransport::MAX_ARGUMENT_LENGTH - WpRedelivery::COPY_RESERVE;
        // The argument an action holds is the WP-Cron one with the origin of
        // Action Scheduler: nine characters longer, and no lease.
        $origin = \strlen(WpActionSchedulerTransport::ORIGIN_ACTION_SCHEDULER) - \strlen(WpActionSchedulerTransport::ORIGIN_WP_CRON);
        $base = \strlen((string) wp_json_encode([$this->sentArgument('')])) + $origin;

        try {
            $this->transport(true)->send(new Envelope(new ConformanceCommand(str_repeat('a', $limit - $base))));
            self::fail('Action Scheduler is not initialised in a unit test');
        } catch (WpTransportException $wpTransportException) {
            self::assertStringContainsString('before Action Scheduler is initialised', $wpTransportException->getMessage(), '7936 characters pass the length check');
        }

        $this->expectException(WpTransportException::class);
        $this->expectExceptionMessageMatches('/encodes to 7937 characters, above the 7936 a message may take/');

        $this->transport(true)->send(new Envelope(new ConformanceCommand(str_repeat('a', $limit + 1 - $base))));
    }

    #[Test]
    public function theCopyOfAMessageAtTheLimitFitsWithANineteenDigitActionId(): void
    {
        $limit = WpActionSchedulerTransport::MAX_ARGUMENT_LENGTH - WpRedelivery::COPY_RESERVE;
        // The argument an Action Scheduler action holds, padded to the limit.
        $argument = ['origin' => WpActionSchedulerTransport::ORIGIN_ACTION_SCHEDULER] + $this->sentArgument('x');
        $argument['headers']['X-Pad'] = '';
        $argument['headers']['X-Pad'] = str_repeat('p', $limit - \strlen((string) wp_json_encode([$argument])));
        self::assertSame($limit, \strlen((string) wp_json_encode([$argument])));
        self::assertSame(19, \strlen((string) PHP_INT_MAX));

        // The largest action id PHP holds and a three-digit redelivery number.
        $copy = WpRedelivery::copy($argument, 999, PHP_INT_MAX);

        self::assertSame(PHP_INT_MAX, $copy[WpRedelivery::SUPERSEDES]);
        self::assertLessThanOrEqual(WpActionSchedulerTransport::MAX_ARGUMENT_LENGTH, \strlen((string) wp_json_encode([$copy])));
    }

    #[Test]
    public function fallsBackToASingleWpCronEvent(): void
    {
        $envelope = $this->transport(false)->send(new Envelope(new ConformanceCommand('x'), [new DelayStamp(1500)]));

        $events = $GLOBALS['__wp_test_scheduled_events'];
        self::assertCount(2, $events, 'the message and its lease');
        self::assertSame('acme_messenger_envelope', $events[0]['hook']);
        self::assertEqualsWithDelta(time() + 2, $events[0]['timestamp'], 1, 'the delay is rounded up to the second');

        $argument = $events[0]['args'][0];
        self::assertSame(WpActionSchedulerTransport::ORIGIN_WP_CRON, $argument['origin']);
        self::assertSame('async', $argument['transport']);
        self::assertSame(0, $argument['redelivery']);
        self::assertArrayNotHasKey('lease', $argument);

        $lease = $events[1]['args'][0];
        self::assertSame($argument['id'], $lease['id']);
        self::assertSame(1, $lease['redelivery']);
        self::assertIsString($lease['lease']);
        self::assertSame($events[0]['timestamp'] + WpRedelivery::leaseDelay(0), $events[1]['timestamp']);

        self::assertSame($argument['id'], $envelope->last(TransportMessageIdStamp::class)?->getId());
    }

    #[Test]
    public function twoEqualMessagesAreNotMerged(): void
    {
        $transport = $this->transport(false);
        $transport->send(new Envelope(new ConformanceCommand('same')));
        $transport->send(new Envelope(new ConformanceCommand('same')));

        $originals = array_values(array_filter($GLOBALS['__wp_test_scheduled_events'], static fn (array $event): bool => !isset($event['args'][0]['lease'])));

        self::assertCount(2, $originals);
        self::assertNotSame($originals[0]['args'], $originals[1]['args'], 'the random id keeps WP-Cron from merging them');
    }

    #[Test]
    public function receiveSideIsInert(): void
    {
        $transport = $this->transport(false);
        $envelope = new Envelope(new ConformanceCommand('x'));

        self::assertSame([], $transport->get());
        $transport->ack($envelope);
        $transport->reject($envelope);
        self::assertSame([], $GLOBALS['__wp_test_scheduled_events']);
    }

    /**
     * The argument the transport wrote for a command carrying `$value`.
     *
     * @return array<string, mixed>
     */
    private function sentArgument(string $value, ?UserContextStamp $stamp = null): array
    {
        $GLOBALS['__wp_test_scheduled_events'] = [];
        $this->transport(false)->send(new Envelope(new ConformanceCommand($value), $stamp instanceof UserContextStamp ? [$stamp] : []));

        return $GLOBALS['__wp_test_scheduled_events'][0]['args'][0];
    }

    /**
     * A value whose lease encodes to exactly `$length` characters: each `a`
     * of the value adds one.
     */
    private function valueOfLength(int $length): string
    {
        $base = $this->leaseLength($this->sentArgument(''));
        self::assertSame($base + 1, $this->leaseLength($this->sentArgument('a')), 'one character of the value is one character of the lease');

        return str_repeat('a', $length - $base);
    }

    /**
     * @param array<string, mixed> $argument
     */
    private function leaseLength(array $argument): int
    {
        return \strlen((string) wp_json_encode([WpCronLease::leaseOf($argument)]));
    }

    private function transport(bool $actionScheduler): WpActionSchedulerTransport
    {
        return new WpActionSchedulerTransport('async', 'acme_messenger_envelope', 'acme', new CommandSerializer(), $actionScheduler);
    }
}
