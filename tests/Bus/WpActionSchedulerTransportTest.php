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

    private function transport(bool $actionScheduler): WpActionSchedulerTransport
    {
        return new WpActionSchedulerTransport('async', 'acme_messenger_envelope', 'acme', new CommandSerializer(), $actionScheduler);
    }
}
