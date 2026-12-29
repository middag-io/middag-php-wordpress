<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Cases\Schedule;

use LogicException;
use Middag\Framework\Bus\Console\RunRecurringCommand;

/**
 * Runs the schedules of a plugin as WordPress does: a process of the site wakes
 * up, and the runner of Action Scheduler looks at what is due. Each look is
 * another process, with its own connection, because the turn of the library is a
 * lock of the connection. It has the time of the case, by libfaketime.
 *
 * The library does not tell for which time a run is, and no rule asks it.
 */
final class ScheduleAdapter
{
    /** The end of a turn in the cases, in seconds. */
    private const int TURN = 3600;

    private const array CLASSES = ['nightly' => 'Nightly', 'quarter' => 'Quarter', 'local' => 'Local', 'local_early' => 'LocalEarly'];

    private string $now = '';

    private int $processes = 0;

    /** @var array<string, array<int, array{process: resource, file: string, since: int}>> the runs that did not end, by their number */
    private array $running = [];

    /** @var array<string, int> */
    private array $count = [];

    /** @param bool $dies whether the process of a run dies before its turn ends */
    public function __construct(private readonly string $folder, private readonly bool $dies = false)
    {
        mkdir("{$folder}/looks");
    }

    public function __destruct()
    {
        foreach (array_merge(...array_values($this->running)) as $run) {
            $this->kill($run['process']);
        }
    }

    /**
     * The plugin is turned on, and its next look begins to count from there.
     *
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function start(array $step): array
    {
        foreach (array_diff_key(self::CLASSES, array_flip($step['only'])) as $class) {
            unlink("{$this->folder}/src/{$class}.php");
        }

        $this->tick($step);

        // The minute in which it is turned on counts, so what is of that minute runs.
        foreach ($this->running as $name => $runs) {
            $this->end($step + ['name' => $name]);
        }

        $this->count = [];

        return [];
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function tick(array $step): array
    {
        // The site looks at every minute, also between the steps of a case. It matters
        // for a run that is still going: Action Scheduler gives it up after 5 minutes,
        // and the library then writes its next time again.
        if ($this->running !== [] && array_filter($this->running) !== []) {
            foreach ([180, 120, 60] as $before) {
                $this->at(['at' => gmdate('c', (int) strtotime($step['at']) - $before)]);

                if ($this->look()[0] !== null) {
                    throw new LogicException("Something began {$before} seconds before the step.");
                }
            }
        }

        $this->at($step);
        [$run, $log] = $this->look();

        return [
            'started' => $run === null ? [] : [$run['schedule']],
            'runs' => $run === null ? [] : [$run['number']],
            'skipped' => $this->skipped($log),
            'person' => $run['person'] ?? null,
        ];
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function end(array $step): array
    {
        $this->at($step);
        $number = $step['run'] ?? array_key_last($this->running[$step['name']] ?? []) ?? throw new LogicException('Nothing runs.');
        $run = $this->running[$step['name']][$number];
        unset($this->running[$step['name']][$number]);
        touch("{$run['file']}.end");

        // Whether it goes to its end, and is not stopped by the test.
        return ['ended' => $this->wait($run['process'])];
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function run(array $step): array
    {
        $this->at($step);
        [$run, $log, $code] = $this->look([self::CLASSES[$step['name']], $step['by']]);

        return [
            'started' => $run !== null,
            'by' => preg_match('/asked by (\w+)/', $log, $match) === 1 ? $match[1] : null,
            'code' => $code === RunRecurringCommand::ALREADY_RUNNING ? 'already_running' : $code,
        ];
    }

    /** @param array<string, mixed> $step */
    private function at(array $step): void
    {
        $this->now = gmdate('Y-m-d H:i:s', (int) strtotime($step['at']));
        // From there the clock of each process goes on, as a real one: Action Scheduler
        // repeats a run for ever when a whole look fits in no time at all.
        file_put_contents("{$this->folder}/now.new", "@{$this->now}");
        rename("{$this->folder}/now.new", "{$this->folder}/now");

        foreach ($this->dies ? $this->running : [] as $name => $runs) {
            foreach ($runs as $number => $run) {
                if (strtotime($this->now) - $run['since'] >= self::TURN) {
                    $this->kill($run['process']);
                    unset($this->running[$name][$number]);
                }
            }
        }
    }

    /**
     * Another process, until it ends or something begins in it.
     *
     * @param list<string> $command
     *
     * @return array{null|array{schedule: string, person: null|int, number: int}, string, null|int}
     */
    private function look(array $command = []): array
    {
        $file = "{$this->folder}/looks/" . ++$this->processes;
        $process = proc_open([PHP_BINARY, __DIR__ . '/look.php', $this->folder, ...$command], [['file', '/dev/null', 'r'], ['file', "{$file}.out", 'w'], ['file', "{$file}.out", 'a']], $pipes, null, [
            'CASE_RUN' => $file,
            'TZ' => 'UTC',
            PHP_OS_FAMILY === 'Darwin' ? 'DYLD_INSERT_LIBRARIES' : 'LD_PRELOAD' => (string) getenv('FAKETIME_LIBRARY'),
            'FAKETIME_TIMESTAMP_FILE' => "{$this->folder}/now",
            'FAKETIME_NO_CACHE' => '1',
            'DONT_FAKE_MONOTONIC' => '1',
        ] + getenv());
        $code = null;
        $end = microtime(true) + 15;

        while (!is_file($file)) {
            if (microtime(true) > $end) {
                $this->kill($process);

                throw new LogicException('The process did not end: ' . substr((string) @file_get_contents("{$file}.log"), 0, 500));
            }

            $status = proc_get_status($process);

            if (!$status['running']) {
                $code = $status['exitcode'];

                break;
            }

            usleep(5_000);
        }

        $log = (string) @file_get_contents("{$file}.log");

        if (!is_file($file)) {
            if ($code !== 0 && $code !== RunRecurringCommand::ALREADY_RUNNING) {
                throw new LogicException("The process ended with {$code}: " . file_get_contents("{$file}.out") . $log);
            }

            return [null, $log, $code];
        }

        $run = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
        $number = $this->count[$run['schedule']] = ($this->count[$run['schedule']] ?? 0) + 1;
        $this->running[$run['schedule']][$number] = ['process' => $process, 'file' => $file, 'since' => (int) strtotime($this->now . ' UTC')];

        return [$run + ['number' => $number], $log, null];
    }

    /** @return list<string> */
    private function skipped(string $log): array
    {
        preg_match_all('/recurring command \S+\\\(\w+) of \w+ was skipped/', $log, $match);

        return array_values(array_map(static fn (string $class): string => (string) array_search($class, self::CLASSES, true), $match[1]));
    }

    /** @param resource $process */
    private function wait($process): bool
    {
        for ($tries = 0; $tries < 400 && proc_get_status($process)['running']; ++$tries) {
            usleep(5_000);
        }
        $status = proc_get_status($process);
        $this->kill($process);

        return !$status['running'] && !$status['signaled'];
    }

    /** @param resource $process */
    private function kill($process): void
    {
        proc_terminate($process, SIGKILL);
        proc_close($process);
    }
}
