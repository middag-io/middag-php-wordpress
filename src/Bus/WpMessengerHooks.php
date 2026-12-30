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
use Middag\WordPress\Support\ActionSchedulerSupport;
use Middag\WordPress\Support\CronSupport;
use Middag\WordPress\Support\HookSupport;
use Psr\Log\LoggerInterface;

/**
 * The messenger hooks of a plugin, registered by the base kernel at boot
 * step 7 (WP-010, rule 6; WP-011): the task on `<component>_messenger_envelope`,
 * the three redelivery hooks and the reconcile of Action Scheduler, and the
 * recurring scheduler. The closures build the task, the redelivery and the
 * scheduler only when a hook fires, so a request that runs no queue builds
 * none of them.
 *
 * The callback of the task hook reads the `origin` that `send()` wrote in the
 * argument, never the path of the current request: a WP-Cron message goes
 * through its {@see WpCronLease}, any other to the task.
 *
 * @internal built by the bootstrap and registered by the base kernel
 */
final class WpMessengerHooks
{
    public const string HOOK_SUFFIX = '_messenger_envelope';

    /** After Action Scheduler's own logger on the same hooks. */
    private const int REDELIVERY_PRIORITY = 20;

    private ?WpCronLease $lease = null;

    /** The action Action Scheduler is running, of any plugin. */
    private ?int $actionId = null;

    /**
     * @param Closure(): WpMessengerTask           $task
     * @param Closure(): WpRedelivery              $redelivery
     * @param null|Closure(): WpFailureRoute       $failures
     * @param null|Closure(): WpRecurringScheduler $scheduler            null when the plugin declares no recurring command
     * @param null|string                          $needsActionScheduler the command class that needs Action Scheduler, or null
     */
    public function __construct(
        private readonly string $component,
        private readonly Closure $task,
        private readonly Closure $redelivery,
        private readonly LoggerInterface $logger,
        private readonly ?Closure $failures = null,
        private readonly int $maxRedeliveries = WpRedelivery::DEFAULT_MAX_REDELIVERIES,
        private readonly ?Closure $scheduler = null,
        private readonly ?string $needsActionScheduler = null,
    ) {}

    public static function hookFor(string $component): string
    {
        return $component . self::HOOK_SUFFIX;
    }

    public function hook(): string
    {
        return self::hookFor($this->component);
    }

    /**
     * Asserts Action Scheduler when a declaration needs it, then attaches the
     * task, the redelivery hooks and the scheduler.
     */
    public function register(): void
    {
        if ($this->needsActionScheduler !== null) {
            ActionSchedulerRequirement::assert($this->needsActionScheduler);
        }

        CronSupport::readBeforeEachWrite();
        HookSupport::addAction($this->component . self::HOOK_SUFFIX, $this->run(...), 10, 1);

        if (ActionSchedulerRequirement::isLoaded()) {
            HookSupport::addAction('action_scheduler_before_execute', function (int|string $actionId): void {
                $this->actionId = (int) $actionId;
            }, 10, 1);
            HookSupport::addAction('action_scheduler_failed_execution', function (int|string $actionId): void {
                ($this->redelivery)()->onFailedExecution($actionId);
            }, self::REDELIVERY_PRIORITY, 1);
            HookSupport::addAction('action_scheduler_unexpected_shutdown', function (int|string $actionId): void {
                ($this->redelivery)()->onUnexpectedShutdown($actionId);
            }, self::REDELIVERY_PRIORITY, 1);
            HookSupport::addAction('action_scheduler_failed_action', function (int|string $actionId): void {
                ($this->redelivery)()->onFailedAction($actionId);
            }, self::REDELIVERY_PRIORITY, 1);
            HookSupport::addAction('action_scheduler_before_process_queue', function (): void {
                ($this->redelivery)()->reconcile();
            }, 10, 0);
        }

        if ($this->scheduler instanceof Closure) {
            ($this->scheduler)()->register();
        }
    }

    /**
     * The callback of the task hook.
     */
    public function run(mixed $argument = null): void
    {
        $argument = \is_array($argument) ? $argument : [];

        if (($argument['origin'] ?? null) === WpActionSchedulerTransport::ORIGIN_WP_CRON) {
            $this->lease ??= new WpCronLease($this->component, $this->task, $this->logger, $this->failures, $this->maxRedeliveries);
            ($this->lease)($argument);

            return;
        }

        if ($this->actionId !== null) {
            // Action Scheduler counts an attempt also when no callback was there.
            ActionSchedulerSupport::log($this->actionId, WpRedelivery::NOTE_STARTED);
        }

        ($this->task)()($argument, $this->moreTime(...));
    }

    /**
     * Moves the time Action Scheduler counts its failure period from, so the
     * action that runs now is not marked failed for at least `$seconds`.
     */
    private function moreTime(int $seconds): void
    {
        if ($this->actionId === null || ActionSchedulerSupport::extendRunning($this->actionId, $this->hook(), time() + $seconds)) {
            return;
        }

        if (ActionSchedulerSupport::status($this->actionId) !== ActionSchedulerSupport::STATUS_RUNNING) {
            $this->logger->warning('A messenger action of {component} asked for more time after Action Scheduler gave it up; its message may run twice.', ['component' => $this->component, 'action_id' => $this->actionId]);
        }
    }
}
