<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Cron;

use Middag\Framework\Kernel\Contract\HostComponentContextInterface;
use Middag\WordPress\Cron\Enum\CronInterval;
use Middag\WordPress\Support\CronSupport;
use Middag\WordPress\Support\HookSupport;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Throwable;

/**
 * Per-component WP-Cron registrar.
 *
 * Wires each event to a {@see CronInterval} instead of a magic recurrence
 * string, and registers the custom intervals on the `cron_schedules` filter
 * keyed by the host component (resolved through the plugin's own DI), so two
 * plugins in the same request keep independent schedules. Interval labels are
 * translated through the host {@see TranslatorInterface}.
 *
 * It schedules a hook, never a command: a command runs on the bus, as a
 * `#[RecurringCommand]` (WP-010, rule 33). Each callback runs inside a guard
 * that logs a `Throwable` once at `error`, with the exception object, and
 * never rethrows: an uncaught exception would end the cron request and the
 * events after it (WP-009, rule 12).
 *
 * @api
 */
final class CronRegistrar
{
    /**
     * @var array<array{hook: string, interval: CronInterval, callback: callable}>
     */
    private array $events = [];

    public function __construct(
        private readonly HostComponentContextInterface $context,
        private readonly TranslatorInterface $translator,
        private readonly LoggerInterface $logger,
    ) {}

    public function addEvent(string $hook, CronInterval $interval, callable $callback): void
    {
        $this->events[] = [
            'hook' => $hook,
            'interval' => $interval,
            'callback' => $this->guard($hook, $callback),
        ];
    }

    public function register(): void
    {
        // Register custom intervals (keyed per-component).
        HookSupport::addFilter('cron_schedules', [$this, 'registerIntervals']);

        // Register events and their callbacks.
        foreach ($this->events as $event) {
            HookSupport::addAction($event['hook'], $event['callback'], 10, \PHP_INT_MAX);

            if (!CronSupport::nextScheduled($event['hook'])) {
                CronSupport::scheduleEvent(
                    $event['interval']->nextRun(),
                    $event['interval']->scheduleKey($this->context->componentName()),
                    $event['hook'],
                );
            }
        }
    }

    public function unregister(): void
    {
        foreach ($this->events as $event) {
            $timestamp = CronSupport::nextScheduled($event['hook']);
            if ($timestamp) {
                CronSupport::unscheduleEvent($timestamp, $event['hook']);
            }
        }
    }

    /**
     * Filter callback: add every {@see CronInterval} to WP cron schedules,
     * keyed `{component}_{case}` so plugins never collide on a shared slot.
     * Pre-existing keys are left untouched.
     */
    public function registerIntervals(array $schedules): array
    {
        $component = $this->context->componentName();

        foreach (CronInterval::cases() as $interval) {
            $key = $interval->scheduleKey($component);
            $schedules[$key] ??= [
                'interval' => $interval->seconds(),
                'display' => $interval->label($this->translator),
            ];
        }

        return $schedules;
    }

    /**
     * Get all registered event hooks.
     */
    public function getRegisteredHooks(): array
    {
        return array_column($this->events, 'hook');
    }

    /**
     * The callback inside the guard: a `Throwable` is logged once, with the
     * exception object, and never rethrown.
     */
    private function guard(string $hook, callable $callback): callable
    {
        return function (mixed ...$args) use ($hook, $callback): void {
            try {
                $callback(...$args);
            } catch (Throwable $throwable) {
                $this->logger->error('The cron event {hook} failed: {exception_class}', [
                    'hook' => $hook,
                    'exception_class' => $throwable::class,
                    'exception' => $throwable,
                ]);
            }
        };
    }
}
