<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Bus;

use Closure;
use Middag\Framework\Bus\Schedule\RecurrenceKind;
use Middag\Framework\Bus\Schedule\RecurringCommandCatalog;
use Middag\Framework\Bus\Schedule\RecurringCommandDeclaration;
use Middag\WordPress\Bus\WpRecurringProjection;
use Middag\WordPress\Bus\WpScheduledCommand;
use Middag\WordPress\Bus\WpScheduleTarget;
use Middag\WordPress\Exception\WordPressConfigurationException;
use Middag\WordPress\Tests\Bus\Fixture\Recurring\PruneCommand;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * WP-010, rules 23 to 26.
 *
 * @internal
 */
final class WpRecurringProjectionTest extends TestCase
{
    #[Test]
    public function cronBecomesAnActionSchedulerCron(): void
    {
        $plan = $this->plan($this->cron('15 3 * * *'), $this->cron('@daily'));

        self::assertSame(WpScheduleTarget::ActionSchedulerCron, $plan[0]->target);
        self::assertSame('15 3 * * *', $plan[0]->cron);
        self::assertSame('@daily', $plan[1]->cron);
        self::assertMatchesRegularExpression('/^acme_recurring_[0-9a-f]{8}$/', $plan[0]->hook);
    }

    #[Test]
    public function frequencyBecomesAWpCronInterval(): void
    {
        $plan = $this->plan($this->every(300), $this->every('PT2H'));

        self::assertSame(WpScheduleTarget::WpCronInterval, $plan[0]->target);
        self::assertSame(300, $plan[0]->intervalSeconds);
        self::assertSame('acme_every_300s', $plan[0]->intervalKey);
        self::assertSame('acme_every_7200s', $plan[1]->intervalKey);
    }

    #[Test]
    public function aCalendarFrequencyBecomesAnActionSchedulerChain(): void
    {
        $plan = $this->plan($this->every('P1M'));

        self::assertSame(WpScheduleTarget::ActionSchedulerChain, $plan[0]->target);
        self::assertSame('P1M', $plan[0]->every);
        self::assertTrue($plan[0]->target->needsActionScheduler());
    }

    #[Test]
    public function refusesSixFieldsHashedAndUnknownMacros(): void
    {
        // Six fields, a hashed form, an expression the parser refuses, @every and an unknown macro.
        foreach (['0 15 3 * * *', '#daily', 'H 3 * * *', '@every 5m', '@reboot'] as $expression) {
            $this->assertRefused($this->cron($expression), 'cron', static function (string $value): void {
                if (str_contains($value, 'H')) {
                    throw new RuntimeException('bad');
                }
            });
        }
    }

    #[Test]
    public function anHourWithNoZoneIsTheSameAsOneInUtc(): void
    {
        [$none] = $this->plan($this->cron('15 3 * * *'));
        [$utc] = $this->plan($this->cron('15 3 * * *', timezone: 'UTC'));

        self::assertSame($none->cron, $utc->cron);
        self::assertSame($none->fingerprint, $utc->fingerprint, 'to write the zone does not schedule it again');
    }

    /**
     * Action Scheduler reads an expression in UTC, so each run schedules the next one.
     */
    #[Test]
    public function anHourInAnotherZoneIsAChain(): void
    {
        [$local] = $this->plan($this->cron('0 3 * * *', timezone: 'America/Sao_Paulo'));
        [$utc] = $this->plan($this->cron('0 3 * * *'));

        self::assertSame(WpScheduleTarget::ActionSchedulerChain, $local->target);
        self::assertSame(WpScheduleTarget::ActionSchedulerCron, $utc->target);
        self::assertSame('0 3 * * *', $local->cron);
        self::assertNotSame($utc->fingerprint, $local->fingerprint, 'another zone is another schedule');
    }

    #[Test]
    public function refusesJitter(): void
    {
        $this->assertRefused($this->every(300, jitter: 10), 'jitter');
        $this->assertRefused($this->cron('0 3 * * *', jitter: 10), 'jitter');
    }

    #[Test]
    public function refusesUnderSixtySeconds(): void
    {
        $this->assertRefused($this->every(59), 'every');
        $this->assertRefused($this->every('PT30S'), 'every');
        self::assertCount(1, $this->plan($this->every(60)));
    }

    #[Test]
    public function aRepeatedAttributeGivesTwoHooks(): void
    {
        $plan = $this->plan($this->cron('0 3 * * *'), $this->every(3600));

        self::assertNotSame($plan[0]->hook, $plan[1]->hook);
        self::assertNotSame($plan[0]->fingerprint, $plan[1]->fingerprint);

        $this->expectException(WordPressConfigurationException::class);
        $this->plan($this->every(3600), $this->every(3600));
    }

    #[Test]
    public function argumentsAreInTheHook(): void
    {
        $plan = $this->plan($this->every(3600, arguments: ['scope' => 'posts']), $this->every(3600, arguments: ['scope' => 'users']));

        self::assertNotSame($plan[0]->hook, $plan[1]->hook);
    }

    #[Test]
    public function refusesTransportsFromAndUntil(): void
    {
        $this->assertRefused(new RecurringCommandDeclaration(PruneCommand::class, 'default', RecurrenceKind::Frequency, frequency: 3600, transports: ['async']), 'transports');
        $this->assertRefused(new RecurringCommandDeclaration(PruneCommand::class, 'default', RecurrenceKind::Frequency, frequency: 3600, from: '2027-01-01'), 'from');
        $this->assertRefused(new RecurringCommandDeclaration(PruneCommand::class, 'default', RecurrenceKind::Frequency, frequency: 3600, until: '2027-01-01'), 'until');
    }

    /**
     * @return list<WpScheduledCommand>
     */
    private function plan(RecurringCommandDeclaration ...$declarations): array
    {
        return WpRecurringProjection::plan(new RecurringCommandCatalog(array_values($declarations)), 'acme', static function (): void {});
    }

    private function assertRefused(RecurringCommandDeclaration $declaration, string $field, ?Closure $probe = null): void
    {
        try {
            WpRecurringProjection::plan(new RecurringCommandCatalog([$declaration]), 'acme', $probe ?? static function (): void {});
            self::fail(sprintf('The declaration must be refused on "%s".', $field));
        } catch (WordPressConfigurationException $wordPressConfigurationException) {
            self::assertStringContainsString(PruneCommand::class, $wordPressConfigurationException->getMessage(), 'the refusal names the command');
            self::assertStringContainsString('"' . $field . '"', $wordPressConfigurationException->getMessage(), 'the refusal names the field');
        }
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function cron(string $expression, ?string $timezone = null, ?int $jitter = null, array $arguments = []): RecurringCommandDeclaration
    {
        return new RecurringCommandDeclaration(PruneCommand::class, 'default', RecurrenceKind::Cron, cron: $expression, timezone: $timezone, jitter: $jitter, arguments: $arguments);
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function every(int|string $frequency, ?int $jitter = null, array $arguments = []): RecurringCommandDeclaration
    {
        return new RecurringCommandDeclaration(PruneCommand::class, 'default', RecurrenceKind::Frequency, frequency: $frequency, jitter: $jitter, arguments: $arguments);
    }
}
