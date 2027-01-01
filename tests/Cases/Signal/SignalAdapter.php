<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Cases\Signal;

use LogicException;
use Middag\Framework\Bus\DependencyInjection\TransportOptions;
use Middag\Framework\Http\Client\OutsideTransactionHttpClient;
use Middag\Framework\Http\Client\RequestIdHttpClient;
use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Observability\RequestId;
use Middag\Framework\Runtime\NoAuthenticator;
use Middag\Framework\Tests\Cases\Applications;
use Middag\Framework\Tests\Cases\RunningApplication;
use Middag\Framework\Tests\Cases\Signal\App\src\Application;
use Middag\Framework\Tests\Cases\TemporaryProject;
use Middag\WordPress\Tests\Cases\Host\ActionQueue;
use Middag\WordPress\Tests\Cases\Host\FrameworkCases;
use ReflectionProperty;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Throwable;

/**
 * Asks a standalone application, and reads the id in the answer,
 * in the line of its log, in a worker and in the header of a call.
 *
 * The ids of the library are random. The first one that is seen is `r-1`.
 */
final class SignalAdapter
{
    /** Only here does the framework give a session on the command line, and each page has one. */
    private const string ENVIRONMENT = 'test';

    private ?RunningApplication $application = null;

    /** @var array<string, string> */
    private array $names = [];

    /** @var list<string> the ids that came from outside */
    private array $sent = [];

    /** @var list<TemporaryProject> the applications that only start */
    private array $others = [];

    private readonly string $log;

    /** @param array<string, mixed> $suite */
    public function __construct(private readonly array $suite, private readonly string $folder)
    {
        [Application::$trusted, Application::$reports, Application::$step, Application::$seen, Application::$reported] = [false, 'somewhere', [], [], []];
        $this->log = $folder . '/php.log';
        Application::$network = $this->network(...);
    }

    public function __destruct()
    {
        array_map(static fn (TemporaryProject $project) => $project->remove(), $this->others);
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function request(array $step): array
    {
        Application::$trusted = $step['trusted'] ?? false;
        $answer = $this->ask('/work', $step);

        if ($step['starts_job'] ?? false) {
            ActionQueue::work();
        }

        preg_match('/A line of the request\..*?"requestId":"([^"]+)"/', (string) file_get_contents($this->log), $line);

        return [
            'id' => $this->name(Application::$seen['request']),
            'answer_id' => $this->name($answer->headers->get(RequestId::HEADER)),
            'log_id' => $this->name($line[1] ?? null),
            'job_id' => $this->name(Application::$seen['job'] ?? null),
            'call_id' => $this->name(Application::$seen['call'] ?? null),
            'from_outside' => Application::$seen['outside'],
        ];
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function fail(array $step): array
    {
        Application::$reports = ($step['reporter'] ?? '') === 'down' ? 'down' : 'somewhere';

        try {
            $status = $this->ask('/fail', $step)->getStatusCode();
        } catch (LogicException $exception) {
            throw $exception;
        } catch (Throwable) {
            // What failed to report went on to who asked.
            $status = null;
        }

        return ['status' => $status, 'reports' => count(Application::$reported), 'broke' => $status === null];
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function begin(array $step): array
    {
        Application::$reports = match (true) {
            !$step['reporting'] => 'nothing',
            $step['reporter'] === null => 'nowhere',
            default => 'somewhere',
        };
        $project = $this->others[] = TemporaryProject::from(FrameworkCases::folder() . '/Signal/App');
        $log = $project->directory . '/php.log';
        $this->logged($log, fn (): RunningApplication => $this->start($project->directory, $this->suite['environment']));

        return ['warning' => str_contains((string) @file_get_contents($log), 'The error reports go nowhere') ? 'no_error_destination' : null];
    }

    /** @param array<string, mixed> $step */
    private function ask(string $path, array $step): Response
    {
        [Application::$step, Application::$seen, Application::$reported] = [$step, [], []];
        $this->sent = [...$this->sent, ...isset($step['sent_id']) ? [$step['sent_id']] : []];
        $request = Request::create('http://localhost' . $path, server: ['REMOTE_ADDR' => '127.0.0.1'] + (isset($step['sent_id']) ? ['HTTP_X_REQUEST_ID' => $step['sent_id']] : []));
        file_put_contents($this->log, '');

        return $this->logged($this->log, function () use ($request): Response {
            $application = $this->application();
            $answer = $application->handle($request);
            // The report goes out after the answer.
            $application->terminate($request, $answer);

            if (!isset(Application::$seen['request'])) {
                throw new LogicException('The request did not reach the controller.');
            }

            return $answer;
        });
    }

    private function application(): RunningApplication
    {
        return $this->application ??= $this->start($this->folder, self::ENVIRONMENT);
    }

    private function start(string $folder, string $environment): RunningApplication
    {
        return Applications::start(
            projectDir: $folder,
            debug: false,
            authenticator: NoAuthenticator::None,
            accessDefault: AccessDefault::Public,
            environment: $environment,
            trustedHosts: ['^localhost$'],
            transports: ['work' => new TransportOptions('doctrine://default?queue_name=work'), 'failed' => new TransportOptions('doctrine://default?queue_name=failed')],
            failureTransport: 'failed',
            rateLimit: null,
            version: $this->suite['version'],
        );
    }

    /**
     * The default logger of the application writes to the log of PHP.
     *
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    private function logged(string $file, callable $work): mixed
    {
        $before = ini_set('error_log', $file);

        try {
            return $work();
        } finally {
            ini_set('error_log', (string) $before);
        }
    }

    private function network(HttpClientInterface $client): void
    {
        if ($client instanceof OutsideTransactionHttpClient) {
            // Around the client of the container since 2.0.0-rc.42.
            $client = (new ReflectionProperty($client, 'client'))->getValue($client);
        }

        if (!$client instanceof RequestIdHttpClient) {
            throw new LogicException('The client of the application is another one.');
        }

        (new ReflectionProperty($client, 'client'))->setValue($client, new MockHttpClient(static function (string $method, string $url, array $options): MockResponse {
            $header = preg_grep('/^' . RequestId::HEADER . ': /i', $options['headers']) ?: [''];
            Application::$seen['call'] = trim(explode(':', (string) reset($header))[1] ?? '') ?: null;

            return new MockResponse();
        }));
    }

    /** The ids of the library are of no use to a case, which counts them. What somebody sent is no id of it, and keeps its name. */
    private function name(?string $id): ?string
    {
        return $id === null || in_array($id, $this->sent, true) ? $id : $this->names[$id] ??= 'r-' . (count($this->names) + 1);
    }
}
