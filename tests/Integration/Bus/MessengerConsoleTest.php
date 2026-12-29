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

use Middag\Framework\Bus\Command\CommandSerializer;
use Middag\Framework\Bus\Context\UserContextStamp;
use Middag\Framework\Logging\Console\DebugLogCommand;
use Middag\Framework\Logging\DebugSwitch;
use Middag\WordPress\Bus\MessengerConsole;
use Middag\WordPress\Bus\WpFailureTransport;
use Middag\WordPress\Cache\WpObjectCacheAdapter;
use Middag\WordPress\Tests\Bus\Fixture\RecordingLogger;
use Middag\WordPress\Tests\Integration\Bus\Fixture\QueueFixtureKernel;
use Middag\WordPress\Tests\Integration\Bus\Fixture\UserProbeCommand;
use Middag\WordPress\Tests\Integration\Bus\Fixture\UserProbeHandler;
use Middag\WordPress\Tests\Integration\Fixtures\RecordingErrorReporter;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * WP-010, rule 19: Symfony's failed-message commands over the plugin's
 * failure table, a retry that runs as the message's user, and two runners
 * that never run the same failed message.
 *
 * @internal
 */
final class MessengerConsoleTest extends MessengerIntegrationTestCase
{
    private int $user = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootPlugin();
        $admin = get_user_by('login', 'admin');
        self::assertNotFalse($admin);
        $this->user = $admin->ID;

        RecordingErrorReporter::take();
        $this->bus()->dispatch(new UserProbeCommand('failed-once', true), [new UserContextStamp($this->user)]);
        self::runAction(self::actions()[0]);
        self::assertSame(1, $this->rows());
    }

    #[Test]
    public function showListsTheFailedMessage(): void
    {
        $output = new BufferedOutput();

        self::assertSame(0, $this->console()->run(['messenger:failed:show'], $output));
        $shown = $output->fetch();
        self::assertStringContainsString(UserProbeCommand::class, $shown);
        self::assertMatchesRegularExpression('/The detail is in the log, under the reference [0-9a-f]{12}\./', $shown);
        self::assertStringNotContainsString('probe: fails once', $shown, 'the text of the exception is in the log only (FW-008)');
    }

    #[Test]
    public function retryHandlesTheMessageAsItsUserAndDeletesTheRow(): void
    {
        self::assertSame(0, $this->console()->run(['retry', '--force'], new BufferedOutput()));

        self::assertSame([['failed-once', $this->user], ['failed-once', $this->user]], UserProbeHandler::$runs);
        self::assertSame(0, $this->rows());
        self::assertSame(0, get_current_user_id());
    }

    #[Test]
    public function theLogOfThePluginHasTheDetailOfACommandThatFails(): void
    {
        $table = $GLOBALS['wpdb']->prefix . QueueFixtureKernel::FAILURE_TABLE;
        $log = (string) tempnam(sys_get_temp_dir(), 'console');
        $previous = ini_set('error_log', $log);
        $GLOBALS['wpdb']->suppress_errors(true);
        $GLOBALS['wpdb']->query("RENAME TABLE {$table} TO {$table}_away");

        try {
            $output = new BufferedOutput();
            self::assertSame(1, $this->console()->run(['show'], $output));
            self::assertStringContainsString('WpTransportException', $output->fetch());
            self::assertMatchesRegularExpression('/The command .*messenger:failed:show.* failed.*WpTransportException/', (string) file_get_contents($log));
        } finally {
            $GLOBALS['wpdb']->query("RENAME TABLE {$table}_away TO {$table}");
            $GLOBALS['wpdb']->suppress_errors(false);
            ini_set('error_log', (string) $previous);
            unlink($log);
        }
    }

    #[Test]
    public function theCommandsAreTheFrameworksServices(): void
    {
        self::assertSame(['messenger:failed:show', 'messenger:failed:retry', 'messenger:failed:remove', 'middag:recurring:run', DebugLogCommand::NAME], $this->console()->names());
    }

    #[Test]
    public function removeDeletesTheRow(): void
    {
        self::assertSame(0, $this->console()->run(['remove', (string) $this->rowId(), '--force'], new BufferedOutput()));

        self::assertSame(0, $this->rows());
        self::assertCount(1, UserProbeHandler::$runs, 'removed, never run');
    }

    #[Test]
    public function twoRunnersNeverRunAFailedMessageTwice(): void
    {
        // Another operator's retry holds the row.
        $other = new WpFailureTransport($GLOBALS['wpdb'], QueueFixtureKernel::FAILURE_TABLE, new CommandSerializer(), new RecordingLogger());
        self::assertNotNull($other->find($this->rowId()));

        self::assertSame(1, $this->console()->run(['retry', (string) $this->rowId(), '--force'], new BufferedOutput()), 'A row another runner holds is not found by a second retry.');

        self::assertSame(0, $this->console()->run(['retry', '--force'], new BufferedOutput()), 'a retry of every message skips the held row');
        self::assertCount(1, UserProbeHandler::$runs, 'the held message never ran a second time');
        self::assertSame(1, $this->rows());
    }

    #[Test]
    public function aRetryThatFailsUnrecoverablyAgainKeepsTheMessage(): void
    {
        self::assertSame(0, $this->console()->run(['remove', (string) $this->rowId(), '--force'], new BufferedOutput()));
        $this->bus()->dispatch(new UserProbeCommand('always-fails', true), [new UserContextStamp($this->user)]);
        self::runAction(self::actions()[0]);
        self::assertSame(1, $this->rows());
        $output = new BufferedOutput();

        self::assertSame(1, $this->console()->run(['retry', '--force'], $output), 'it ran and failed');
        self::assertStringContainsString('1 message(s) failed again.', $output->fetch());

        self::assertCount(3, UserProbeHandler::$runs);
        self::assertSame(1, $this->rows(), 'only a person removes a failed message');
    }

    #[Test]
    public function aWorkThatFailedForGoodIsReportedAndAWrongCallIsNot(): void
    {
        $reports = RecordingErrorReporter::take();
        self::assertSame(['work_failed'], array_map(static fn (array $report): string => $report[2]['code'], $reports), 'the one of setUp()');
        self::assertSame('probe: fails once', $reports[0][1]);

        self::assertSame(1, $this->console()->run(['retry', '999', '--force'], new BufferedOutput()));
        self::assertSame(2, $this->console()->run(['retry', '--nothing'], new BufferedOutput()));
        self::assertSame([], RecordingErrorReporter::take(), 'a wrong call is no error of the plugin');
    }

    #[Test]
    public function theDetailedLogOfOnePartIsOnForTheOtherProcesses(): void
    {
        $output = new BufferedOutput();
        self::assertSame(0, $this->console()->run([DebugLogCommand::NAME, 'orders', '--minutes=30'], $output));
        self::assertStringContainsString('"orders" is on until', $output->fetch());
        self::assertSame([true, false], self::asAnotherProcessSees());

        self::assertSame(0, $this->console()->run([DebugLogCommand::NAME, 'orders', '--off'], new BufferedOutput()));
        self::assertSame([false, false], self::asAnotherProcessSees());
        self::assertSame(2, $this->console()->run([DebugLogCommand::NAME, 'orders', '--minutes=61'], new BufferedOutput()));
        self::assertSame(2, $this->console()->run([DebugLogCommand::NAME], new BufferedOutput()));
    }

    /**
     * What a process that starts now, with nothing in memory, reads.
     *
     * @return array{bool, bool} the parts `orders` and `invoices`
     */
    private static function asAnotherProcessSees(): array
    {
        wp_cache_flush();
        $switch = new DebugSwitch(new WpObjectCacheAdapter(QueueFixtureKernel::COMPONENT));

        return [$switch->isOn('orders'), $switch->isOn('invoices')];
    }

    private function console(): MessengerConsole
    {
        $console = QueueFixtureKernel::get(MessengerConsole::class);
        self::assertInstanceOf(MessengerConsole::class, $console);

        return $console;
    }

    private function rows(): int
    {
        return (int) $GLOBALS['wpdb']->get_var('SELECT COUNT(*) FROM ' . $GLOBALS['wpdb']->prefix . QueueFixtureKernel::FAILURE_TABLE);
    }

    private function rowId(): int
    {
        return (int) $GLOBALS['wpdb']->get_var('SELECT id FROM ' . $GLOBALS['wpdb']->prefix . QueueFixtureKernel::FAILURE_TABLE);
    }
}
