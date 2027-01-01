<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Cases\Schedule;

use Middag\Framework\Tests\Cases\Known;
use Middag\Framework\Tests\Cases\Outcome;
use Middag\Framework\Tests\Cases\TemporaryProject;
use Middag\WordPress\Tests\Cases\Host\ActionQueue;
use Middag\WordPress\Tests\Cases\Host\FrameworkCases;
use Middag\WordPress\Tests\Cases\Host\WordPressTestCase;
use PHPUnit\Framework\Attributes\Test;

/** @internal */
final class ScheduleCasesTest extends WordPressTestCase
{
    private ?TemporaryProject $project = null;

    protected function setUp(): void
    {
        if (!is_file((string) getenv('FAKETIME_LIBRARY'))) {
            self::fail('Say FAKETIME_LIBRARY, the file of libfaketime. README.md says where it is.');
        }
        parent::setUp();
    }

    protected function tearDown(): void
    {
        $this->project?->remove();
        parent::tearDown();
    }

    #[Test]
    public function aScheduleRunsAsNobody(): void
    {
        $this->project = TemporaryProject::from(FrameworkCases::folder() . '/Schedule/App');
        $schedule = new ScheduleAdapter($this->project->directory);
        $schedule->start(['at' => '2026-05-01T00:00Z', 'only' => ['nightly']]);

        self::assertSame(['nightly'], ($run = $schedule->tick(['at' => '2026-05-01T03:00Z']))['started']);
        self::assertNull($run['person']);
    }

    /** The list of Action Scheduler follows the code. */
    #[Test]
    public function theListOfTheHostFollowsTheCode(): void
    {
        $this->project = TemporaryProject::from(FrameworkCases::folder() . '/Schedule/App');
        $folder = $this->project->directory;
        $schedule = new ScheduleAdapter($folder);
        $schedule->start(['at' => '2026-05-01T00:01Z', 'only' => ['nightly', 'quarter']]);
        $list = static fn (): array => array_column(array_filter(ActionQueue::actions(), static fn (array $action): bool => $action['status'] === 'pending'), 'due');
        self::assertCount(2, $list());

        // A new version: one leaves the code, one changes its time, and one is new.
        file_put_contents("{$folder}/version", '1.1.0');
        unlink("{$folder}/src/Quarter.php");
        file_put_contents("{$folder}/src/Nightly.php", str_replace('0 3 * * *', '0 4 * * *', (string) file_get_contents("{$folder}/src/Nightly.php")));
        copy(FrameworkCases::folder() . '/Schedule/App/src/Local.php', "{$folder}/src/Local.php");

        self::assertSame([], $schedule->tick(['at' => '2026-05-01T03:00Z'])['started']);
        self::assertSame(['nightly'], $schedule->tick(['at' => '2026-05-01T04:00Z'])['started']);
        self::assertCount(1, $list());
        $schedule->end(['at' => '2026-05-01T04:01Z', 'name' => 'nightly']);
        self::assertSame(['local'], $schedule->tick(['at' => '2026-05-01T06:30Z'])['started']);
    }

    protected static function set(): string
    {
        return 'schedule';
    }

    protected static function known(): array
    {
        $due = 'The library does not tell a run for which time it is.';

        return [
            't02' => new Known(Outcome::Missing, $due, [2 => ['due']]),
            't03' => new Known(Outcome::Missing, $due, [2 => ['due']]),
            't09' => new Known(Outcome::NotHere, 'The turn is a lock of the connection, and ends when the process that has it ends, so nobody comes back late to a turn of another: see t08. A process that hangs and does not die keeps its turn, and each next run is skipped with a warning.', [3 => ['runs'], 4 => ['ended'], 5 => ['skipped']]),
        ];
    }

    protected function adapter(array $suite, array $case, string $path): ScheduleAdapter
    {
        $this->project = TemporaryProject::from(FrameworkCases::folder() . '/Schedule/App');

        return new ScheduleAdapter($this->project->directory, str_starts_with($case['name'], 't08'));
    }
}
