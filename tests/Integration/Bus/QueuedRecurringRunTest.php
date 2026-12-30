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

use Middag\WordPress\Bus\WpRecurringTurnStore;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Tests\Integration\Bus\Fixture\SlowQueueKernel;
use PHPUnit\Framework\Attributes\Test;

/**
 * WP-010, rule 28: a recurring command that goes to the queue has one run at a
 * time. Each process here is a real one, with its own WordPress and connection.
 *
 * @internal
 */
final class QueuedRecurringRunTest extends MessengerIntegrationTestCase
{
    private const string COMPONENT = SlowQueueKernel::COMPONENT;

    private const string TABLE = 'slow_it_messenger_failures';

    private string $directory;

    /** @var list<resource> */
    private array $running = [];

    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['wpdb']->query('DROP TABLE IF EXISTS ' . $GLOBALS['wpdb']->prefix . self::TABLE);
        delete_option('slow_it_schema_version');
        self::resetQueue(self::COMPONENT);
        WpRecurringTurnStore::clear(self::COMPONENT);
        SlowQueueKernel::activate();
        WpKernel::resetAll();
        $this->directory = sys_get_temp_dir() . '/mwp-turn-' . bin2hex(random_bytes(6));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        foreach ($this->running as $process) {
            proc_terminate($process, 9);
            proc_close($process);
        }

        array_map(unlink(...), glob($this->directory . '/*') ?: []);
        rmdir($this->directory);
        WpRecurringTurnStore::clear(self::COMPONENT);
        self::resetQueue(self::COMPONENT);
        parent::tearDown();
    }

    #[Test]
    public function theNextRunWaitsForTheOneInTheQueueAndForTheOneThatRuns(): void
    {
        $this->process('tick');
        self::assertCount(1, $this->waiting());

        self::assertStringContainsString('was skipped', $this->process('tick'));
        self::assertCount(1, $this->waiting());

        $worker = $this->start('work');
        self::assertCount(0, $this->waiting());
        self::assertStringContainsString('was skipped', $this->process('tick'), 'it runs in another process');
        self::assertCount(0, $this->waiting());
        $this->process('work');
        self::assertCount(1, $this->started(), 'a second worker finds nothing');

        $this->finish($worker);
        self::assertStringNotContainsString('was skipped', $this->process('tick'));
        self::assertCount(1, $this->waiting());
    }

    #[Test]
    public function aWorkerThatIsKilledKeepsTheTurnUntilItsWorkEndsInAnother(): void
    {
        $this->process('tick');
        $this->kill($this->start('work'));
        self::assertStringContainsString('was skipped', $this->process('tick'), 'nobody knows that it died');

        $this->endsIn(5);
        $this->timePasses();
        self::assertCount(1, $this->waiting(), 'the lost delivery is tried again');
        self::assertGreaterThan(time() + 3600, $this->until(), 'and its turn has the time for it');
        self::assertStringContainsString('was skipped', $this->process('tick'));

        $this->finish($this->start('work'));
        self::assertStringNotContainsString('was skipped', $this->process('tick'));
        self::assertCount(1, $this->waiting());
    }

    #[Test]
    public function workThatIsLostForGoodGivesTheTurnBack(): void
    {
        $this->process('tick');
        $this->kill($this->start('work'));
        $this->timePasses();
        $this->kill($this->start('work'));
        self::assertStringContainsString('was skipped', $this->process('tick'));

        $this->timePasses();

        self::assertSame('1', $GLOBALS['wpdb']->get_var('SELECT COUNT(*) FROM ' . $GLOBALS['wpdb']->prefix . self::TABLE));
        self::assertStringNotContainsString('was skipped', $this->process('tick'));
        self::assertCount(1, $this->waiting());
    }

    #[Test]
    public function aTurnPastItsTimeEndsAndALateDeliveryDoesNotEndTheNext(): void
    {
        global $wpdb;

        $this->process('tick');
        // Nobody read the queue for a day.
        $this->endsIn(-1);
        self::assertStringContainsString('ended by its time', $this->process('tick'));
        self::assertCount(2, $this->waiting());

        $late = $this->waiting()[0];
        self::assertSame(1, $wpdb->update($wpdb->actionscheduler_actions, ['status' => 'paused'], ['action_id' => $this->waiting()[1]]));
        $this->finish($this->start('work'));
        self::assertNotContains($late, $this->waiting());

        self::assertStringContainsString('was skipped', $this->process('tick'), 'the second one still waits');
    }

    /**
     * @return list<int>
     */
    private function waiting(): array
    {
        return self::actions('pending', self::COMPONENT);
    }

    /**
     * The turn, as the options of the site have it.
     *
     * @return array{name: string, value: array<string, mixed>}
     */
    private function turn(): array
    {
        global $wpdb;

        $rows = $wpdb->get_results("SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE 'slow\\_it\\_recurring\\_turn\\_%'", ARRAY_A);
        self::assertCount(1, $rows);

        return ['name' => $rows[0]['option_name'], 'value' => json_decode($rows[0]['option_value'], true, 8, JSON_THROW_ON_ERROR)];
    }

    private function until(): int
    {
        return $this->turn()['value']['until'];
    }

    private function endsIn(int $seconds): void
    {
        global $wpdb;

        ['name' => $name, 'value' => $value] = $this->turn();
        self::assertSame(1, $wpdb->update($wpdb->options, ['option_value' => json_encode(['until' => time() + $seconds] + $value)], ['option_name' => $name]));
    }

    /**
     * @return list<string>
     */
    private function started(): array
    {
        return glob($this->directory . '/started-*') ?: [];
    }

    /** The failure period of Action Scheduler passes, and its cleaner runs. */
    private function timePasses(): void
    {
        global $wpdb;

        $wpdb->update($wpdb->actionscheduler_actions, ['last_attempt_gmt' => '2000-01-01 00:00:00', 'last_attempt_local' => '2000-01-01 00:00:00'], ['status' => 'in-progress']);
        $this->process('clean');
    }

    /**
     * What the process wrote, its log included.
     */
    private function process(string $what): string
    {
        $process = $this->open($what);

        for ($i = 0; $i < 600 && proc_get_status($process)['running']; ++$i) {
            usleep(50_000);
        }

        self::assertFalse(proc_get_status($process)['running'], $what . ' ends');
        array_pop($this->running);
        proc_close($process);

        return (string) file_get_contents($this->directory . '/output');
    }

    /**
     * A worker in the middle of its work.
     *
     * @return resource
     */
    private function start(string $what)
    {
        $before = \count($this->started());
        $process = $this->open($what);

        for ($i = 0; $i < 600 && \count($this->started()) === $before; ++$i) {
            usleep(50_000);
            clearstatcache();
        }

        self::assertCount($before + 1, $this->started(), (string) file_get_contents($this->directory . '/output'));

        return $process;
    }

    /**
     * @param resource $worker
     */
    private function finish($worker): void
    {
        touch($this->directory . '/go');

        for ($i = 0; $i < 600 && proc_get_status($worker)['running']; ++$i) {
            usleep(50_000);
        }

        self::assertFalse(proc_get_status($worker)['running'], 'the worker ends');
        unlink($this->directory . '/go');
    }

    /**
     * @param resource $worker
     */
    private function kill($worker): void
    {
        proc_terminate($worker, 9);

        for ($i = 0; $i < 100 && proc_get_status($worker)['running']; ++$i) {
            usleep(50_000);
        }

        self::assertFalse(proc_get_status($worker)['running']);
    }

    /**
     * @return resource
     */
    private function open(string $what)
    {
        $output = $this->directory . '/output';
        $process = proc_open([PHP_BINARY, __DIR__ . '/Fixture/slow-process.php', $what], [['file', '/dev/null', 'r'], ['file', $output, 'w'], ['file', $output, 'a']], $pipes, null, ['TURN_DIR' => $this->directory] + getenv());
        self::assertIsResource($process);
        $this->running[] = $process;

        return $process;
    }
}
