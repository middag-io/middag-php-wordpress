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
use Middag\Framework\Bus\Schedule\RecurrenceKind;
use Middag\Framework\Bus\Schedule\RecurringCommandCatalog;
use Middag\Framework\Bus\Schedule\RecurringCommandDeclaration;
use Middag\WordPress\Exception\WordPressConfigurationException;
use Throwable;

/**
 * Maps the `#[RecurringCommand]` catalog to what WordPress runs, without
 * calling WordPress (WP-010, rules 23 to 26):
 *
 * - a cron expression of five fields, or one of the six macros, in UTC, to an
 *   Action Scheduler cron action;
 * - a calendar frequency to an Action Scheduler chain;
 * - a fixed frequency of 60 seconds or more to a WP-Cron event on the
 *   interval `<component>_every_<seconds>s`.
 *
 * Everything else is refused, naming the command, the field and the reason:
 * six fields, a hashed form, `@every` and any other macro, an expression the
 * parser refuses, a time zone other than UTC, a jitter, a frequency under 60
 * seconds, `transports`, `from` and `until`, and two identical declarations.
 *
 * @api
 */
final class WpRecurringProjection
{
    public const int MINIMUM_INTERVAL = 60;

    /** The macros Action Scheduler's bundled parser knows. */
    private const array MACROS = ['@yearly', '@annually', '@monthly', '@weekly', '@daily', '@hourly'];

    /**
     * @param null|Closure(string): void $cronProbe throws when the parser refuses an expression; Action Scheduler's parser when null and loaded
     *
     * @return list<WpScheduledCommand>
     *
     * @throws WordPressConfigurationException for a declaration WordPress cannot run
     */
    public static function plan(RecurringCommandCatalog $catalog, string $component, ?Closure $cronProbe = null): array
    {
        $cronProbe ??= self::defaultProbe();
        $plan = [];
        $hashes = [];

        foreach ($catalog->all() as $declaration) {
            self::refuseUnsupported($declaration);

            $fingerprint = self::fingerprint($declaration);
            $hash = substr($fingerprint, 0, 8);

            if (isset($hashes[$hash])) {
                throw self::refusal($declaration, 'declaration', 'it is declared twice with the same schedule and arguments');
            }

            $hashes[$hash] = true;
            $hook = $component . WpRecurringScheduler::INFIX . $hash;

            if ($declaration->kind === RecurrenceKind::Cron && !self::isUtc($declaration->timezone)) {
                // Action Scheduler reads an expression in UTC: each run schedules the next one, on the clock of the zone.
                $plan[] = new WpScheduledCommand($hook, $hash, WpScheduleTarget::ActionSchedulerChain, $declaration->commandClass, $fingerprint, cron: self::cron($declaration, $cronProbe));

                continue;
            }

            if ($declaration->kind === RecurrenceKind::Cron) {
                $plan[] = new WpScheduledCommand($hook, $hash, WpScheduleTarget::ActionSchedulerCron, $declaration->commandClass, $fingerprint, cron: self::cron($declaration, $cronProbe));

                continue;
            }

            $seconds = $declaration->frequencySeconds();

            if ($seconds === null) {
                $plan[] = new WpScheduledCommand($hook, $hash, WpScheduleTarget::ActionSchedulerChain, $declaration->commandClass, $fingerprint, every: (string) $declaration->frequency);

                continue;
            }

            if ($seconds < self::MINIMUM_INTERVAL) {
                throw self::refusal($declaration, 'every', sprintf('%d seconds is under the %d seconds WP-Cron can run', $seconds, self::MINIMUM_INTERVAL));
            }

            $plan[] = new WpScheduledCommand($hook, $hash, WpScheduleTarget::WpCronInterval, $declaration->commandClass, $fingerprint, intervalSeconds: $seconds, intervalKey: sprintf('%s_every_%ds', $component, $seconds));
        }

        return $plan;
    }

    /**
     * The full sha1 of the class, the kind, the expression or interval and the
     * arguments: a repeated attribute with another schedule or other arguments
     * is another declaration. A cron in a zone other than UTC has the zone too.
     */
    public static function fingerprint(RecurringCommandDeclaration $declaration): string
    {
        $isCron = $declaration->kind === RecurrenceKind::Cron;

        return sha1(implode('|', [
            $declaration->commandClass,
            $declaration->kind->value,
            $isCron ? (string) $declaration->cron : (string) $declaration->frequency,
            (string) json_encode($declaration->arguments),
            ...($isCron && !self::isUtc($declaration->timezone) ? [(string) $declaration->timezone] : []),
        ]));
    }

    private static function isUtc(?string $timezone): bool
    {
        return $timezone === null || $timezone === 'UTC';
    }

    private static function refuseUnsupported(RecurringCommandDeclaration $declaration): void
    {
        if ($declaration->transports !== null && $declaration->transports !== []) {
            throw self::refusal($declaration, 'transports', 'routing is #[AsMessage]; a host action has no redispatch list');
        }

        foreach (['from' => $declaration->from, 'until' => $declaration->until] as $field => $value) {
            if ($value !== null) {
                throw self::refusal($declaration, $field, 'WordPress projects no start or end date');
            }
        }

        if ($declaration->jitter !== null && $declaration->jitter > 0) {
            throw self::refusal($declaration, 'jitter', 'neither WP-Cron nor Action Scheduler has a jitter');
        }
    }

    /**
     * @param null|Closure(string): void $probe
     */
    private static function cron(RecurringCommandDeclaration $declaration, ?Closure $probe): string
    {
        $expression = trim((string) $declaration->cron);

        if (str_contains($expression, '#')) {
            throw self::refusal($declaration, 'cron', 'a hashed expression has no Action Scheduler form');
        }

        if (str_starts_with($expression, '@')) {
            if (!\in_array($expression, self::MACROS, true)) {
                throw self::refusal($declaration, 'cron', sprintf('"%s" is not one of the macros Action Scheduler knows (%s)', $expression, implode(', ', self::MACROS)));
            }
        } elseif (\count(preg_split('/\s+/', $expression) ?: []) !== 5) {
            throw self::refusal($declaration, 'cron', 'Action Scheduler takes five fields, with no seconds');
        }

        if ($probe instanceof Closure) {
            try {
                $probe($expression);
            } catch (Throwable $throwable) {
                throw self::refusal($declaration, 'cron', "Action Scheduler's parser refuses it: " . $throwable->getMessage());
            }
        }

        return $expression;
    }

    /**
     * @return null|Closure(string): void
     */
    private static function defaultProbe(): ?Closure
    {
        // Action Scheduler's bundled parser, a global class with no namespace.
        $parser = 'CronExpression';

        if (!class_exists($parser, false)) {
            return null;
        }

        return static function (string $expression) use ($parser): void {
            // The class was checked with class_exists() above; the call is
            // dynamic because the parser is an optional dependency.
            $parser::factory($expression);
        };
    }

    private static function refusal(RecurringCommandDeclaration $declaration, string $field, string $reason): WordPressConfigurationException
    {
        return new WordPressConfigurationException(sprintf('#[RecurringCommand] on "%s", field "%s": %s.', $declaration->commandClass, $field, $reason));
    }
}
