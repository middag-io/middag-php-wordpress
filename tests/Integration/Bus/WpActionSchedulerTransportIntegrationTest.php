<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Bus;

use ActionScheduler;
use Middag\Framework\Bus\Command\CommandSerializer;
use Middag\Framework\Bus\Conformance\ConformanceCommand;
use Middag\WordPress\Bus\WpActionSchedulerTransport;
use Middag\WordPress\Bus\WpMessengerHooks;
use Middag\WordPress\Exception\WpTransportException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;

/**
 * WP-010, rules 2 and 3, the Action Scheduler path against the real package.
 *
 * @internal
 */
#[CoversClass(WpActionSchedulerTransport::class)]
final class WpActionSchedulerTransportIntegrationTest extends MessengerIntegrationTestCase
{
    #[Test]
    public function enqueuesAsyncWithoutDelay(): void
    {
        $this->transport()->send(new Envelope(new ConformanceCommand('now')));

        [$action] = self::actions();
        self::assertSame(WpMessengerHooks::hookFor(self::GROUP), ActionScheduler::store()->fetch_action((string) $action)->get_hook());
        self::assertSame('async', self::argumentOf($action)['transport']);
        self::assertSame(WpActionSchedulerTransport::ORIGIN_ACTION_SCHEDULER, self::argumentOf($action)['origin']);
        self::assertEqualsWithDelta(time(), ActionScheduler::store()->get_date((string) $action)->getTimestamp(), 2);
    }

    #[Test]
    public function schedulesSingleWithDelayRoundedUp(): void
    {
        $this->transport()->send(new Envelope(new ConformanceCommand('later'), [new DelayStamp(90_001)]));

        [$action] = self::actions();
        self::assertEqualsWithDelta(time() + 91, ActionScheduler::store()->get_date((string) $action)->getTimestamp(), 1);
    }

    #[Test]
    public function zeroReturnThrows(): void
    {
        $refuse = static fn (): int => 0;
        add_filter('pre_as_enqueue_async_action', $refuse);

        try {
            $this->transport()->send(new Envelope(new ConformanceCommand('refused')));
            self::fail('A 0 return of Action Scheduler must throw.');
        } catch (WpTransportException $wpTransportException) {
            self::assertStringContainsString('no action id', $wpTransportException->getMessage());
        } finally {
            remove_filter('pre_as_enqueue_async_action', $refuse);
        }
    }

    #[Test]
    public function returnsTheIdStamp(): void
    {
        $envelope = $this->transport()->send(new Envelope(new ConformanceCommand('id')));

        self::assertSame((string) self::actions()[0], (string) $envelope->last(TransportMessageIdStamp::class)?->getId());
    }

    private function transport(): WpActionSchedulerTransport
    {
        return new WpActionSchedulerTransport('async', WpMessengerHooks::hookFor(self::GROUP), self::GROUP, new CommandSerializer());
    }
}
