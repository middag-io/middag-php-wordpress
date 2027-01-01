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

use Closure;
use DateTimeImmutable;
use Middag\Framework\Bus\Contract\RecurringTurnInterface;
use Middag\Framework\Bus\Schedule\QueuedTurns;
use Middag\Framework\Bus\Schedule\RecurringCommandCatalog;
use Middag\Framework\Bus\Schedule\RecurringCommandDeclaration;
use Middag\Framework\Observability\ErrorReports;
use Middag\WordPress\Exception\WpTransportException;
use Middag\WordPress\Support\ActionSchedulerSupport;
use Middag\WordPress\Support\HookSupport;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Scheduler\Trigger\PeriodicalTrigger;
use Throwable;

/**
 * Runs the compiled recurring plan (WP-010, rules 28 and 29).
 *
 * A tick receives the fingerprint of its declaration, builds the command with
 * `createEnvelope()` and dispatches it on the bus, so routing decides inline or
 * queued. It dispatches with no current user (user 0) and restores the user
 * of the request in a `finally`, so an inline handler never runs as whoever
 * loaded the runner request. It logs a failure once, with the exception object, and never
 * rethrows. A chain tick schedules the next run first.
 *
 * One run at a time for each schedule: a tick that finds the run before it
 * still going, also one that a person started by hand, is skipped, with a
 * `warning`, and does not wait in line ({@see RecurringTurnInterface}). The turn
 * covers what runs in the tick, and also a command that the routing sends to a
 * queue: the next one waits until that work ends ({@see QueuedTurns}). Time lost,
 * with the site off, gives one run.
 *
 * The reconcile writes the plan to Action Scheduler and WP-Cron when the
 * state option or the schedule differs from it. It runs on the hourly WP-Cron
 * event `<component>_recurring_reconcile` and before an Action Scheduler
 * batch, never on a front, admin or REST request.
 *
 * @internal
 */
final class WpRecurringScheduler
{
    public const string INFIX = '_recurring_';

    public const string RECONCILE = 'reconcile';

    public const string STATE_SUFFIX = '_recurring_state';

    /** @var list<WpScheduledCommand> */
    private readonly array $plan;

    /** @var null|array<string, RecurringCommandDeclaration> */
    private ?array $declarations = null;

    /**
     * @param list<array{hook: string, hash: string, target: string, commandClass: class-string, fingerprint: string, cron: ?string, intervalSeconds: ?int, every: ?string, intervalKey: ?string}> $plan
     * @param Closure(): RecurringCommandCatalog                                                                                                                                                   $catalog
     * @param Closure(): MessageBusInterface                                                                                                                                                       $bus
     */
    public function __construct(
        private readonly string $component,
        array $plan,
        private readonly Closure $catalog,
        private readonly Closure $bus,
        private readonly LoggerInterface $logger,
        private readonly RecurringTurnInterface $turn,
        private readonly ?ErrorReports $reports = null,
    ) {
        $this->plan = array_map(WpScheduledCommand::fromArray(...), $plan);
    }

    /**
     * @return list<WpScheduledCommand>
     */
    public function plan(): array
    {
        return $this->plan;
    }

    public function register(): void
    {
        HookSupport::addFilter('cron_schedules', $this->intervals(...), 10, 1);

        foreach ($this->plan as $command) {
            HookSupport::addAction($this->component . self::INFIX . $command->hash, $this->tick(...), 10, 1);
        }

        HookSupport::addAction($this->component . self::INFIX . self::RECONCILE, $this->reconcile(...), 10, 0);

        if (ActionSchedulerRequirement::isLoaded()) {
            HookSupport::addAction('action_scheduler_before_process_queue', $this->reconcile(...), 10, 0);
        }

        if (wp_next_scheduled($this->component . self::INFIX . self::RECONCILE) === false) {
            wp_schedule_event(time(), 'hourly', $this->component . self::INFIX . self::RECONCILE);
        }
    }

    /**
     * @param array<string, array{interval: int, display: string}> $schedules
     *
     * @return array<string, array{interval: int, display: string}>
     */
    public function intervals(mixed $schedules): array
    {
        $schedules = \is_array($schedules) ? $schedules : [];

        foreach ($this->plan as $command) {
            if ($command->intervalKey !== null && $command->intervalSeconds !== null) {
                $schedules[$command->intervalKey] ??= ['interval' => $command->intervalSeconds, 'display' => $command->intervalKey];
            }
        }

        return $schedules;
    }

    public function tick(mixed $fingerprint = null): void
    {
        // A system callback: whoever loaded the runner request (the cookies of
        // the async-request runner, ALTERNATE_WP_CRON) is not its user.
        $previous = get_current_user_id();
        wp_set_current_user(0);

        try {
            $declaration = $this->declarations()[\is_string($fingerprint) ? $fingerprint : ''] ?? null;

            if ($declaration === null) {
                $this->logger->error('A recurring tick of {component} names no declaration of the plan.', ['component' => $this->component]);

                return;
            }

            foreach ($this->plan as $command) {
                if ($command->fingerprint === $fingerprint && $command->target === WpScheduleTarget::ActionSchedulerChain) {
                    ActionSchedulerSupport::scheduleSingle($this->nextRun($command), $command->hook, [$command->fingerprint], $this->component);
                }
            }

            $ran = $this->turn->run($declaration, function () use ($declaration): void {
                ($this->bus)()->dispatch($declaration->createEnvelope());
            });

            if (!$ran) {
                $this->logger->warning('A run of the recurring command {command} of {component} was skipped: the one before did not end.', ['command' => $declaration->commandClass, 'component' => $this->component]);
            }
        } catch (Throwable $throwable) {
            if ($throwable instanceof HandlerFailedException && \count($throwable->getWrappedExceptions()) === 1) {
                $throwable = array_values($throwable->getWrappedExceptions())[0];
            }

            $this->logger->error('The recurring command of {component} failed: {exception_class}', [
                'component' => $this->component,
                'exception_class' => $throwable::class,
                'exception' => $throwable,
            ]);
            // No worker runs a tick, so no event of a failed work says it.
            $this->reports?->ofWorkWithNoWorker($throwable);
        } finally {
            wp_set_current_user($previous);
        }
    }

    /**
     * Writes the plan when the state option or the schedule differs from it.
     */
    public function reconcile(): void
    {
        $fingerprint = sha1(implode('|', array_map(static fn (WpScheduledCommand $command): string => $command->fingerprint, $this->plan)));
        $state = get_option($this->component . self::STATE_SUFFIX);
        $recorded = \is_array($state) && \is_array($state['hooks'] ?? null) ? array_values(array_filter($state['hooks'], \is_string(...))) : [];

        if (\is_array($state) && ($state['fingerprint'] ?? null) === $fingerprint && !$this->anyVanished()) {
            return;
        }

        $planned = array_map(static fn (WpScheduledCommand $command): string => $command->hook, $this->plan);

        foreach (array_diff($recorded, $planned) as $stale) {
            self::unscheduleHook($stale, $this->component);
        }

        foreach ($this->plan as $command) {
            // The name of a hook has what it declares, so one that the plugin
            // wrote and that is still there is right, also when somebody moved it.
            if (\in_array($command->hook, $recorded, true) && $this->isScheduled($command)) {
                continue;
            }

            self::unscheduleHook($command->hook, $this->component);

            try {
                match ($command->target) {
                    WpScheduleTarget::ActionSchedulerCron => ActionSchedulerSupport::scheduleCron(time(), (string) $command->cron, $command->hook, [$command->fingerprint], $this->component),
                    WpScheduleTarget::ActionSchedulerChain => ActionSchedulerSupport::scheduleSingle($this->nextRun($command), $command->hook, [$command->fingerprint], $this->component),
                    WpScheduleTarget::WpCronInterval => wp_schedule_event(time() + (int) $command->intervalSeconds, (string) $command->intervalKey, $command->hook, [$command->fingerprint]),
                };
            } catch (WpTransportException $wpTransportException) {
                $this->logger->error('The recurring command {command} of {component} could not be scheduled.', ['command' => $command->commandClass, 'component' => $this->component, 'exception' => $wpTransportException]);
            }
        }

        update_option($this->component . self::STATE_SUFFIX, ['fingerprint' => $fingerprint, 'hooks' => $planned], true);
    }

    /**
     * Unschedules every recorded hook and the reconcile event, and deletes the
     * state option, so a reactivated plugin writes the plan again. Needs no
     * container.
     */
    public static function clear(string $component): void
    {
        $state = get_option($component . self::STATE_SUFFIX);

        foreach (\is_array($state) && \is_array($state['hooks'] ?? null) ? $state['hooks'] : [] as $hook) {
            if (\is_string($hook) && self::isRecurringHook($component, $hook)) {
                self::unscheduleHook($hook, $component);
            }
        }

        wp_unschedule_hook($component . self::INFIX . self::RECONCILE);
        delete_option($component . self::STATE_SUFFIX);
    }

    /**
     * Whether a hook is one of the component's recurring hooks: the 8 hex of
     * a declaration or the reconcile event, never a hook of another component.
     */
    public static function isRecurringHook(string $component, string $hook): bool
    {
        return preg_match('/^' . preg_quote($component . self::INFIX, '/') . '(?:[0-9a-f]{8}|' . self::RECONCILE . ')$/D', $hook) === 1;
    }

    private static function unscheduleHook(string $hook, string $group): void
    {
        ActionSchedulerSupport::unscheduleAll($hook, $group);
        wp_unschedule_hook($hook);
    }

    private function anyVanished(): bool
    {
        foreach ($this->plan as $command) {
            if (!$this->isScheduled($command)) {
                return true;
            }
        }

        return false;
    }

    private function isScheduled(WpScheduledCommand $command): bool
    {
        return $command->target->needsActionScheduler()
            ? ActionSchedulerSupport::hasScheduled($command->hook, $this->component)
            : wp_next_scheduled($command->hook, [$command->fingerprint]) !== false;
    }

    /**
     * @return array<string, RecurringCommandDeclaration>
     */
    private function declarations(): array
    {
        if ($this->declarations === null) {
            $this->declarations = [];

            foreach (($this->catalog)()->all() as $declaration) {
                $this->declarations[WpRecurringProjection::fingerprint($declaration)] = $declaration;
            }
        }

        return $this->declarations ?? [];
    }

    private function nextRun(WpScheduledCommand $command): int
    {
        $now = new DateTimeImmutable();
        $next = $command->cron === null
            ? (new PeriodicalTrigger((string) $command->every, $now))->getNextRunDate($now)
            : ($this->declarations()[$command->fingerprint] ?? null)?->nextRunInItsZone($now);

        return $next instanceof DateTimeImmutable ? $next->getTimestamp() : $now->getTimestamp() + 86400;
    }
}
