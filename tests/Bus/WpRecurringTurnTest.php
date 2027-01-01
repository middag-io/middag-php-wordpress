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

use Middag\Framework\Bus\Schedule\RecurrenceKind;
use Middag\Framework\Bus\Schedule\RecurringCommandDeclaration;
use Middag\WordPress\Bus\WpRecurringTurn;
use Middag\WordPress\Tests\Bus\Fixture\Recurring\PruneCommand;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use wpdb;

/**
 * WP-010, rule 28: what the turn does with each answer of the database.
 *
 * @internal
 */
final class WpRecurringTurnTest extends TestCase
{
    private mixed $previous = null;

    protected function setUp(): void
    {
        $this->previous = $GLOBALS['wpdb'] ?? null;
    }

    protected function tearDown(): void
    {
        $GLOBALS['wpdb'] = $this->previous;
    }

    #[Test]
    #[DataProvider('answers')]
    public function theDatabaseDecidesAndAMissingGuardDoesNotStopTheTask(?string $answer, bool $runs, int $asked): void
    {
        $GLOBALS['wpdb'] = $wpdb = $this->database($answer);
        $ran = false;

        self::assertSame($runs, (new WpRecurringTurn('acme'))->run($this->declaration(), static function () use (&$ran): void {
            $ran = true;
        }));
        self::assertSame($runs, $ran);
        self::assertSame($asked, $wpdb->asked, 'only a turn that was taken is given back');
    }

    /**
     * @return iterable<string, array{?string, bool, int}>
     */
    public static function answers(): iterable
    {
        yield 'the lock is free' => ['1', true, 2];

        yield 'another run has it' => ['0', false, 1];

        yield 'a database with no named locks' => [null, true, 1];
    }

    #[Test]
    public function withoutADatabaseTheTaskRuns(): void
    {
        $GLOBALS['wpdb'] = null;
        $ran = false;

        self::assertTrue((new WpRecurringTurn('acme'))->run($this->declaration(), static function () use (&$ran): void {
            $ran = true;
        }));
        self::assertTrue($ran);
    }

    #[Test]
    public function aFailureGivesTheTurnBack(): void
    {
        $GLOBALS['wpdb'] = $wpdb = $this->database('1');
        $failure = new RuntimeException('the work failed');
        $caught = null;

        try {
            (new WpRecurringTurn('acme'))->run($this->declaration(), static fn (): never => throw $failure);
        } catch (RuntimeException $runtimeException) {
            $caught = $runtimeException;
        }

        self::assertSame($failure, $caught);
        self::assertSame(2, $wpdb->asked);
    }

    /**
     * @return object{asked: int}&wpdb
     */
    private function database(?string $answer): object
    {
        return new class($answer) extends wpdb {
            public int $asked = 0;

            public function __construct(private readonly ?string $answer) {}

            public function get_var(?string $query = null, int $x = 0, int $y = 0): ?string
            {
                ++$this->asked;

                return $this->answer;
            }
        };
    }

    private function declaration(): RecurringCommandDeclaration
    {
        return new RecurringCommandDeclaration(PruneCommand::class, 'default', RecurrenceKind::Cron, cron: '0 3 * * *');
    }
}
