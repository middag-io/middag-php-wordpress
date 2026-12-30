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

/**
 * Real processes of one site, each with its own WordPress and connection, over
 * the recurring command of SlowQueueKernel, which goes to the queue.
 *
 * @internal
 */
abstract class QueuedRunTestCase extends MessengerIntegrationTestCase
{
    /** Whether the processes run on a site that has WP-Cron only. */
    protected const bool WITHOUT_ACTION_SCHEDULER = false;

    protected const string COMPONENT = SlowQueueKernel::COMPONENT;

    protected const string TABLE = 'slow_it_messenger_failures';

    protected string $directory;

    /** @var list<resource> */
    private array $running = [];

    /** @var array<int, string> the output of each process, by its place in the list */
    private array $outputs = [];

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

    /**
     * The turn, as the options of the site have it.
     *
     * @return array{name: string, value: array<string, mixed>}
     */
    protected function turn(): array
    {
        global $wpdb;

        $rows = $wpdb->get_results("SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE 'slow\\_it\\_recurring\\_turn\\_%'", ARRAY_A);
        self::assertCount(1, $rows);

        return ['name' => $rows[0]['option_name'], 'value' => json_decode($rows[0]['option_value'], true, 8, JSON_THROW_ON_ERROR)];
    }

    protected function until(): int
    {
        return $this->turn()['value']['until'];
    }

    protected function endsIn(int $seconds): void
    {
        global $wpdb;

        ['name' => $name, 'value' => $value] = $this->turn();
        self::assertSame(1, $wpdb->update($wpdb->options, ['option_value' => json_encode(['until' => time() + $seconds] + $value)], ['option_name' => $name]));
    }

    /**
     * @return list<string>
     */
    protected function started(): array
    {
        return glob($this->directory . '/started-*') ?: [];
    }

    /**
     * What the process wrote, its log included.
     */
    protected function process(string $what): string
    {
        $process = $this->open($what);
        $this->ends($process);

        return $this->written($process);
    }

    /**
     * @param resource $process
     */
    protected function ends($process): void
    {
        for ($i = 0; $i < 600 && proc_get_status($process)['running']; ++$i) {
            usleep(50_000);
        }

        self::assertFalse(proc_get_status($process)['running'], 'the process ends');
    }

    /**
     * A worker in the middle of its work.
     *
     * @return resource
     */
    protected function start(string $what)
    {
        $before = \count($this->started());
        $process = $this->open($what);

        for ($i = 0; $i < 600 && \count($this->started()) === $before; ++$i) {
            usleep(50_000);
            clearstatcache();
        }

        self::assertCount($before + 1, $this->started(), $this->written($process));

        return $process;
    }

    /**
     * @param resource $worker
     */
    protected function finish($worker): void
    {
        touch($this->directory . '/go');
        $this->ends($worker);
        unlink($this->directory . '/go');
    }

    /**
     * @param resource $worker
     */
    protected function kill($worker): void
    {
        proc_terminate($worker, 9);

        for ($i = 0; $i < 100 && proc_get_status($worker)['running']; ++$i) {
            usleep(50_000);
        }

        self::assertFalse(proc_get_status($worker)['running']);
    }

    /**
     * @param resource $process
     */
    protected function written($process): string
    {
        return (string) file_get_contents($this->outputs[(int) array_search($process, $this->running, true)]);
    }

    /**
     * @return resource
     */
    protected function open(string $what)
    {
        $output = $this->directory . '/output-' . \count($this->running);
        $process = proc_open([PHP_BINARY, __DIR__ . '/Fixture/slow-process.php', $what], [['file', '/dev/null', 'r'], ['file', $output, 'w'], ['file', $output, 'a']], $pipes, null, ['TURN_DIR' => $this->directory, 'TURN_WITHOUT_ACTION_SCHEDULER' => static::WITHOUT_ACTION_SCHEDULER ? '1' : '0'] + getenv());
        self::assertIsResource($process);
        $this->running[] = $process;
        $this->outputs[] = $output;

        return $process;
    }
}
