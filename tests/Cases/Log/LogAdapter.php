<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Cases\Log;

use LogicException;
use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Logging\LoggerFactory;
use Middag\Framework\Logging\LogTrace;
use Middag\Framework\Logging\NullActorResolver;
use Middag\Framework\Logging\NullOriginResolver;
use Middag\Framework\Logging\Redactor\DefaultSecretRedactor;
use Middag\Framework\Observability\RequestId;
use Middag\Framework\Runtime\NoAuthenticator;
use Middag\Framework\Tests\Cases\Applications;
use Middag\Framework\Tests\Cases\Log\App\src\Line;
use Middag\Framework\Tests\Cases\Log\BreaksWhenRead;
use Middag\Framework\Tests\Cases\Log\HttpError;
use Middag\Framework\Tests\Cases\Log\PaymentError;
use Middag\Framework\Tests\Cases\TemporaryProject;
use Middag\WordPress\Tests\Cases\Host\FrameworkCases;
use Middag\WordPress\Tests\Cases\Host\Words;
use stdClass;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Throwable;

/**
 * Writes the line of a step with the logger of the library, and reads back the
 * line that the library wrote. It hides nothing, cuts nothing and adds no field.
 *
 * Two ways in: the default logger that a service of a plugin
 * receives, and a channel of {@see LoggerFactory}, which a host uses.
 */
final class LogAdapter
{
    public const string APPLICATION = 'application';

    public const string CHANNEL = 'channel';

    private int $step = 0;

    /** @param array<string, mixed> $suite */
    public function __construct(private readonly array $suite, private readonly string $path, private readonly TemporaryProject $project) {}

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function write(array $step): array
    {
        // The library has one way to say a national document: the configuration of
        // the redactor. What a module declares arrives by it too.
        $declared = $step['declared'] ?? [];
        Line::$names = [...$step['also'] ?? [], ...array_column($declared, 'name')];
        Line::$shapes = array_map(static fn (string $shape): string => "~{$shape}~", [...$step['shapes'] ?? [], ...array_column($declared, 'shape')]);
        Line::$level = $step['level'] === 'warn' ? 'warning' : $step['level'];
        Line::$message = $step['event'] ?? $step['text'];
        Line::$fields = $this->fields($step);
        Line::$request = $step['request'] ?? null;
        Line::$reached = false;
        Line::$written = '';

        $folder = $this->project->directory . '/step-' . ++$this->step;
        $broken = ($step['output'] ?? '') === 'broken';
        $line = $this->path === self::CHANNEL ? $this->channel($folder, $broken) : $this->application($folder, $broken);

        if (!Line::$reached) {
            throw new LogicException('The service did not reach the log: ' . @file_get_contents($folder . '.log'));
        }

        $end = ['written' => $line !== '', 'broke' => !Line::$wentOn, 'has' => isset($step['look_for']) && str_contains($line, $step['look_for'])];

        if ($line === '') {
            return $end;
        }

        $read = $this->read($line);

        return $end + $read + ['named' => preg_match('/^[a-z][a-z0-9_]*$/D', (string) ($read['event'] ?? '')) === 1];
    }

    private function application(string $folder, bool $broken): string
    {
        mkdir($folder);
        $copy = TemporaryProject::from(FrameworkCases::folder() . '/Log/App');
        $before = ini_get('error_log');
        // The default logger writes to the log of PHP. Broken: its folder does not exist.
        Line::$file = $broken ? $folder . '/missing/php.log' : $folder . '.log';
        ini_set('error_log', Line::$file);

        try {
            $console = Applications::start(
                projectDir: $copy->directory,
                debug: false,
                authenticator: NoAuthenticator::None,
                accessDefault: AccessDefault::Public,
                environment: $this->suite['environment'],
                trustedHosts: ['^localhost$'],
                rateLimit: null,
                version: $this->suite['version'],
            )->console();
            $console->setAutoExit(false);
            $console->run(new ArrayInput(['command' => 'write']), new NullOutput());
        } finally {
            ini_set('error_log', (string) $before);
            $copy->remove();
        }

        // One line of the step; the start of the application writes its own.
        $lines = array_filter(explode("\n", Line::$written), static fn (string $line): bool => str_contains($line, ' [proof] '));

        return (string) end($lines);
    }

    private function channel(string $folder, bool $broken): string
    {
        // Broken: the folder of the log is a file.
        $broken ? touch($folder) : mkdir($folder);
        $requestId = new RequestId();
        $requestId->set(Line::$request);
        $before = ini_get('error_log');
        ini_set('error_log', $folder . '.log');

        try {
            Line::write((new LoggerFactory(
                $folder,
                new NullActorResolver(),
                new NullOriginResolver(),
                redactor: new DefaultSecretRedactor(Line::$names, Line::$shapes),
                trace: new LogTrace($requestId, $this->suite['version'], $this->suite['environment']),
            ))->forChannel());
        } catch (Throwable) {
            // Line::$wentOn says that who wrote received the error.
        } finally {
            ini_set('error_log', (string) $before);
        }

        $files = glob($folder . '/*/*/*.log') ?: [];

        return $files === [] ? '' : rtrim((string) file_get_contents($files[0]));
    }

    /**
     * The values that the case describes.
     *
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    private function fields(array $step): array
    {
        $fields = $step['fields'];

        if ($step['expand'] ?? false) {
            $fields = array_map(static fn (array $field): array|string => isset($field['list'])
                ? array_fill(0, $field['times'], $field['list'])
                : str_repeat($field['repeat'], $field['times']) . ($field['then'] ?? ''), $fields);
        }

        if (isset($step['error'])) {
            $cause = $step['error']['cause'];
            $fields['exception'] = new PaymentError($step['error']['message'], $step['error']['code'], new HttpError($cause['message']));
        }

        if (($step['odd'] ?? '') === 'circular') {
            $fields['odd'] = new stdClass();
            $fields['odd']->self = $fields['odd'];
        }

        if (($step['odd'] ?? '') === 'breaks') {
            $fields['odd'] = new BreaksWhenRead();
        }

        return $fields;
    }

    /** @return array<string, mixed> */
    private function read(string $line): array
    {
        $shape = $this->path === self::CHANNEL
            ? '/^\[[^\]]+\] \[[^\]]*\] \[[^\]]*\] (?<level>[A-Z]+): (?<message>.*?)(?<fields>\{.*\}|\[\])? (?<trace>\{"requestId".*\})$/s'
            : '/^\[[^\]]+\] \[proof\] (?<level>[A-Z]+) (?<message>.*?) \| actor=\S* origin=\S* \| (?<fields>\{.*\})$/s';

        if (preg_match($shape, strtr($line, Words::MARKS), $match) !== 1) {
            throw new LogicException("The line cannot be read: {$line}");
        }

        $fields = json_decode($match['fields'] === '' ? '[]' : $match['fields'], true, 512, JSON_THROW_ON_ERROR);
        $trace = $this->path === self::CHANNEL ? json_decode($match['trace'], true, 512, JSON_THROW_ON_ERROR) : $fields['_trace'];
        unset($fields['_trace']);

        if (is_string($fields['exception'] ?? null)) {
            $fields['error'] = $this->error($fields['exception']);
            unset($fields['exception']);
        }

        return [
            'level' => $match['level'] === 'WARNING' ? 'warn' : strtolower($match['level']),
            'message' => $match['message'],
            'fields' => $fields,
        ] + $trace;
    }

    /**
     * The two loggers write an error in one text: Monolog with its causes, and the one of WordPress with its trace.
     *
     * @return null|array<string, mixed>
     */
    private function error(string $text): ?array
    {
        preg_match_all('/\[object\] \((?<name>[\w\\\]+)\(code: (?<code>[^)]*)\): (?<message>.*?) at \S+:\d+\)/s', $text, $links, PREG_SET_ORDER);
        $error = null;

        if ($links === [] && preg_match('/^(?<name>[\w\\\]+): (?<message>.*?) at \S+:\d+\n/s', $text, $match) === 1) {
            return ['name' => substr((string) strrchr($match['name'], '\\'), 1), 'message' => $match['message']];
        }

        foreach (array_reverse($links) as $link) {
            $error = ['name' => substr((string) strrchr($link['name'], '\\'), 1), 'message' => $link['message']]
                + ($link['code'] === '0' ? [] : ['code' => $link['code']])
                + ($error === null ? [] : ['cause' => $error]);
        }

        return $error;
    }
}
