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

use Middag\Framework\Bus\Schedule\RecurrenceKind;
use Middag\Framework\Bus\Schedule\RecurringCommandCatalog;
use Middag\Framework\Bus\Schedule\RecurringCommandDeclaration;
use Middag\Framework\Logging\LogTrace;
use Middag\Framework\Logging\Redactor\DefaultSecretRedactor;
use Middag\Framework\Logging\Redactor\ThrowableTextRedactor;
use Middag\Framework\Observability\Contract\ErrorReporterInterface;
use Middag\Framework\Observability\ErrorReports;
use Middag\Framework\Observability\RequestId;
use Middag\WordPress\Bus\WpRecurringProjection;
use Middag\WordPress\Bus\WpRecurringScheduler;
use Middag\WordPress\Bus\WpRecurringTurn;
use Middag\WordPress\Bus\WpScheduledCommand;
use Middag\WordPress\Tests\Bus\Fixture\RecordingLogger;
use Middag\WordPress\Tests\Bus\Fixture\Recurring\PruneCommand;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Throwable;

/**
 * WP-010, rules 28 and 29, the parts that need no Action Scheduler; the
 * reconcile against the real package and WP-Cron is in
 * `Integration\Bus\WpRecurringSchedulerIntegrationTest`.
 *
 * @internal
 */
final class WpRecurringSchedulerTest extends TestCase
{
    /** @var list<object> */
    private array $dispatched = [];

    protected function setUp(): void
    {
        $GLOBALS['__wp_test_actions'] = [];
        $GLOBALS['__wp_test_filters'] = [];
        $GLOBALS['__wp_test_recurring_events'] = [];
        unset($GLOBALS['__wp_test_next_scheduled']);
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__wp_test_actions'], $GLOBALS['__wp_test_filters'], $GLOBALS['__wp_test_recurring_events'], $GLOBALS['__wp_test_options']);
    }

    #[Test]
    public function tickDispatchesTheCommand(): void
    {
        [$scheduler, $fingerprint] = $this->scheduler(null);

        $scheduler->tick($fingerprint);

        self::assertCount(1, $this->dispatched);
        self::assertInstanceOf(Envelope::class, $this->dispatched[0], 'the envelope says which run it is, for the turn of a queued one');
        $command = $this->dispatched[0]->getMessage();
        self::assertInstanceOf(PruneCommand::class, $command);
        self::assertSame('posts', $command->scope, 'built with the declared arguments');
    }

    #[Test]
    public function tickLogsAndNeverRethrows(): void
    {
        $cause = new RuntimeException('prune failed');
        $logger = new RecordingLogger();
        $reporter = new class implements ErrorReporterInterface {
            /** @var list<array{string, mixed}> */
            public array $reports = [];

            public function report(Throwable $throwable, array $context = []): void
            {
                $this->reports[] = [$throwable->getMessage(), $context['error']['code'] ?? null];
            }
        };
        $reports = new ErrorReports(static fn (): ErrorReporterInterface => $reporter, new LogTrace(new RequestId()), new ThrowableTextRedactor(new DefaultSecretRedactor()), new NullLogger());
        [$scheduler, $fingerprint] = $this->scheduler(new HandlerFailedException(new Envelope(new PruneCommand()), [$cause]), $logger, $reports);

        $scheduler->tick($fingerprint);

        self::assertSame([['prune failed', 'work_failed']], $reporter->reports);

        self::assertCount(1, $logger->records);
        self::assertSame('error', $logger->records[0]['level']);
        self::assertSame($cause, $logger->records[0]['context']['exception'], 'the one nested exception, unwrapped');
    }

    #[Test]
    public function reconcileNeverRunsOnAFrontRequest(): void
    {
        [$scheduler] = $this->scheduler(null);

        $scheduler->register();

        $hooks = array_keys($GLOBALS['__wp_test_actions']);
        sort($hooks);
        self::assertSame(['acme_recurring_' . substr(WpRecurringProjection::fingerprint($this->declaration()), 0, 8), 'acme_recurring_reconcile'], $hooks, 'the tick and the hourly WP-Cron reconcile only: no init, admin or REST hook');
        self::assertSame('hourly', $GLOBALS['__wp_test_recurring_events'][0]['recurrence']);
        self::assertSame('acme_recurring_reconcile', $GLOBALS['__wp_test_recurring_events'][0]['hook']);
        self::assertArrayHasKey('cron_schedules', $GLOBALS['__wp_test_filters']);
    }

    #[Test]
    public function theIntervalIsRegistered(): void
    {
        [$scheduler] = $this->scheduler(null);

        self::assertSame(['acme_every_3600s' => ['interval' => 3600, 'display' => 'acme_every_3600s']], $scheduler->intervals([]));
    }

    #[Test]
    public function aRecurringHookIsNeverAnotherComponents(): void
    {
        self::assertTrue(WpRecurringScheduler::isRecurringHook('acme', 'acme_recurring_0a1b2c3d'));
        self::assertTrue(WpRecurringScheduler::isRecurringHook('acme', 'acme_recurring_reconcile'));
        self::assertFalse(WpRecurringScheduler::isRecurringHook('acme', 'acme_recurring_recurring_0a1b2c3d'), 'the hook of the component "acme_recurring"');
        self::assertFalse(WpRecurringScheduler::isRecurringHook('acme', 'acme_x_recurring_0a1b2c3d'));
        self::assertFalse(WpRecurringScheduler::isRecurringHook('acme', 'acme_recurring_0a1b2c3'));
    }

    private function declaration(): RecurringCommandDeclaration
    {
        return new RecurringCommandDeclaration(PruneCommand::class, 'default', RecurrenceKind::Frequency, frequency: 3600, arguments: ['scope' => 'posts']);
    }

    /**
     * @return array{WpRecurringScheduler, string}
     */
    private function scheduler(?Throwable $failure, ?RecordingLogger $logger = null, ?ErrorReports $reports = null): array
    {
        $catalog = new RecurringCommandCatalog([$this->declaration()]);
        $plan = WpRecurringProjection::plan($catalog, 'acme');
        $bus = new class($this->dispatched, $failure) implements MessageBusInterface {
            /**
             * @param list<object> $dispatched
             */
            public function __construct(private array &$dispatched, private readonly ?Throwable $failure) {}

            public function dispatch(object $message, array $stamps = []): Envelope
            {
                $this->dispatched[] = $message;

                if ($this->failure instanceof Throwable) {
                    throw $this->failure;
                }

                return new Envelope($message);
            }
        };

        $scheduler = new WpRecurringScheduler(
            'acme',
            array_map(static fn (WpScheduledCommand $command): array => $command->toArray(), $plan),
            static fn (): RecurringCommandCatalog => $catalog,
            static fn (): MessageBusInterface => $bus,
            $logger ?? new RecordingLogger(),
            new WpRecurringTurn('acme'),
            $reports,
        );

        return [$scheduler, $plan[0]->fingerprint];
    }
}
