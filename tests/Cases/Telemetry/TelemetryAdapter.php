<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Cases\Telemetry;

use DateTimeImmutable;
use LogicException;
use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Runtime\NoAuthenticator;
use Middag\Framework\Tests\Cases\Applications;
use Middag\Framework\Tests\Cases\RunningApplication;
use Middag\Framework\Tests\Cases\Telemetry\App\src\CaseClock;
use Middag\Framework\Tests\Cases\Telemetry\App\src\Services;
use Middag\Framework\Tests\Cases\TemporaryProject;
use Middag\WordPress\Bus\MessengerConsole;
use Middag\WordPress\Tests\Cases\Host\CaseKernel;
use Middag\WordPress\Tests\Cases\Host\Words;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\HttpFoundation\Request;

/**
 * Writes with the loggers of a standalone application in production, and reads
 * the files back. Two ways in for a line: the default logger, which goes to the
 * log of PHP, and the log of a part, which is a channel of the logger factory.
 */
final class TelemetryAdapter
{
    public const string APPLICATION = 'application';

    public const string CHANNEL = 'channel';

    private string $version;

    private ?RunningApplication $application = null;

    private ?Services $services = null;

    /** @param array<string, mixed> $suite */
    public function __construct(private readonly array $suite, private readonly string $path, private readonly TemporaryProject $project)
    {
        $this->version = $suite['version'];
        CaseClock::$now = 0;
        ini_set('error_log', $project->directory . '/php.log');
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function line(array $step): array
    {
        $level = $step['level'] === 'warn' ? 'warning' : $step['level'];

        $written = $this->written(fn () => $this->logger('orders')->log($level, $step['event'], $step['fields']));
        $line = self::read($written[0] ?? '');

        return [
            'lines' => count($written),
            'level' => $line['level'],
            'read_back' => ($line['fields']['name'] ?? null) === $step['fields']['name'],
        ];
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function debug_line(array $step): array
    {
        $this->anotherProcess();

        return ['written' => $this->written(fn () => $this->services()->parts->forChannel($step['part'])->debug('detail')) !== []];
    }

    /**
     * What `wp <root> log debug` calls.
     *
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function debug_on(array $step): array
    {
        $this->anotherProcess();
        $this->application();
        $output = new BufferedOutput();
        $code = CaseKernel::get(MessengerConsole::class)->run(['middag:log:debug', $step['part'], ...isset($step['seconds']) ? ['--minutes=' . intdiv($step['seconds'], 60)] : []], $output);
        $answer = trim($output->fetch());

        if ($code === 0 && preg_match('/is on until (\S+)\./', $answer, $match) === 1) {
            return ['until' => (new DateTimeImmutable($match[1]))->getTimestamp()];
        }

        return match (true) {
            str_contains($answer, 'Say for how long') => ['error' => 'end_required'],
            preg_match('/from 1 to (\d+) seconds/', $answer, $match) === 1 => ['error' => 'too_long', 'largest' => (int) $match[1]],
            default => throw new LogicException("The command said: {$answer}"),
        };
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function wait(array $step): array
    {
        CaseClock::$now += $step['seconds'];

        return [];
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function signal(array $step): array
    {
        return self::read($this->written(fn () => $this->logger('orders')->warning('order_paid'))[0] ?? '')['trace'];
    }

    /**
     * Another process of the application, with that version, receives a request.
     *
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function start(array $step): array
    {
        $this->version = $step['version'];
        $this->anotherProcess();
        // The plugin starts when WordPress loads it, before it answers anything.
        $before = strlen($this->files());
        $this->application()->handle(Request::create('/'));

        return ['marked' => str_contains(substr($this->files(), $before), 'version_started')];
    }

    /** What one says to the application, the next one finds only in what the library keeps. */
    private function anotherProcess(): void
    {
        $this->application = null;
        $this->services = null;
    }

    private function logger(string $part): LoggerInterface
    {
        return $this->path === self::APPLICATION ? $this->services()->logger : $this->services()->parts->forChannel($part);
    }

    /** @return list<string> the lines that came to the files while the work ran */
    private function written(callable $work): array
    {
        $this->services();
        $before = $this->files();
        $work();

        return array_values(array_filter(explode("\n", substr($this->files(), strlen($before))), static fn (string $line): bool => $line !== ''));
    }

    private function files(): string
    {
        $files = [$this->project->directory . '/php.log', ...glob($this->project->directory . '/logs/*/*/*.log') ?: []];

        return implode('', array_map(static fn (string $file): string => is_file($file) ? (string) file_get_contents($file) : '', $files));
    }

    /** @return array{level: null|string, fields: array<string, mixed>, trace: array<string, mixed>} */
    private static function read(string $line): array
    {
        if (preg_match('/(?<level>DEBUG|INFO|WARNING|ERROR):? [a-z_]+ ?(?:\| actor=\S* origin=\S* \| )?(?<rest>\{.*)$/', $line, $match) !== 1) {
            return ['level' => null, 'fields' => [], 'trace' => []];
        }

        // The fields and what the line carries are one object in the default
        // logger, and two in a channel.
        $rest = preg_replace('/ \[\]$/', '', $match['rest']);
        $parts = json_decode('[' . preg_replace('/\} \{(?="requestId")/', '},{', (string) $rest) . ']', true, 512, JSON_THROW_ON_ERROR);
        $trace = $parts[0]['_trace'] ?? end($parts);
        $trace['environment'] = Words::of(Words::ENVIRONMENTS, $trace['environment']);

        return [
            'level' => ['WARNING' => 'warn'][$match['level']] ?? strtolower($match['level']),
            'fields' => $parts[0],
            'trace' => $trace,
        ];
    }

    private function services(): Services
    {
        if (!$this->services instanceof Services) {
            $this->console()->run(['command' => 'services']);
            $this->services = Services::$received;
        }

        return $this->services;
    }

    private function console(): ApplicationTester
    {
        $console = $this->application()->console();
        $console->setAutoExit(false);

        return new ApplicationTester($console);
    }

    private function application(): RunningApplication
    {
        return $this->application ??= Applications::start(
            projectDir: $this->project->directory,
            debug: false,
            authenticator: NoAuthenticator::None,
            accessDefault: AccessDefault::Public,
            environment: $this->suite['environment'],
            trustedHosts: ['^localhost$'],
            rateLimit: null,
            version: $this->version,
        );
    }
}
