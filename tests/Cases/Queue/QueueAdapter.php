<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Cases\Queue;

use Fiber;
use LogicException;
use Middag\Framework\Bus\DependencyInjection\TransportOptions;
use Middag\Framework\Bus\Worker\DeliveryDeadlineException;
use Middag\Framework\Bus\Worker\HeldDeliveryException;
use Middag\Framework\Bus\Worker\LostDeliveryException;
use Middag\Framework\Database\Contract\ConnectionAdapterInterface;
use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Runtime\NoAuthenticator;
use Middag\Framework\Tests\Cases\Applications;
use Middag\Framework\Tests\Cases\Queue\App\src\CaseClock;
use Middag\Framework\Tests\Cases\Queue\App\src\NotACommand;
use Middag\Framework\Tests\Cases\Queue\App\src\Services;
use Middag\Framework\Tests\Cases\Queue\Undone;
use Middag\Framework\Tests\Cases\RunningApplication;
use Middag\WordPress\Bus\WpFailureRoute;
use Middag\WordPress\Tests\Cases\Host\ActionQueue;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Runs the steps on the queue of a plugin: the real Action Scheduler, the bus
 * that a service receives, and the commands of what failed.
 *
 * Each worker is another turn of the runner over the same database, and stops in
 * the middle of the work, in a fiber, until the case says how it ends. The table
 * of actions is the queue: nothing is announced, and a job that ended well is an
 * action that is complete. What a step asks about a job is read in the row.
 */
final class QueueAdapter
{
    private const array TYPES = ['plain', 'receipt', 'charge', 'sync'];

    private readonly Warnings $warnings;

    private readonly MessageBusInterface $bus;

    private readonly ConnectionAdapterInterface $connection;

    /** The worker that stays, and that finds what the others left. */
    private readonly RunningApplication $survivor;

    /**
     * Every worker, until the process ends. PHP runs the `finally` of a fiber when it
     * takes it away, and a worker that died runs nothing. The one of Action Scheduler
     * (`process_action()`) puts back an error handler: late, it took the one of PHPUnit
     * out of the next case, when Xdebug in the mode `develop` held the fiber until then.
     *
     * @var list<Fiber<mixed, mixed, mixed, mixed>>
     */
    private static array $kept = [];

    /** @var array<string, list<Fiber<mixed, mixed, mixed, mixed>>> the workers that took each job, in order */
    private array $workers = [];

    /** @var array<string, array{type: string, at: int}> */
    private array $sent = [];

    /** The job that reached the handler the last time that a worker began. */
    private ?string $reached = null;

    /** When the case began, by the clock of the machine, and how far the database is from it. */
    private readonly int $began;

    private int $waited = 0;

    /** @param array<string, mixed> $suite */
    public function __construct(private readonly array $suite, private readonly string $folder)
    {
        CaseClock::$now = CaseClock::START;
        $this->began = time();
        NotACommand::$built = 0;
        Services::$received = null;
        $this->warnings = new Warnings();
        $this->survivor = $this->application();
        $this->command($this->survivor, ['command' => 'services']);
        $services = Services::$received ?? throw new LogicException('The service received nothing.');
        $this->bus = $services->bus;
        $this->connection = $services->connection;
    }

    public static function typeOf(string $class): string
    {
        return strtolower(substr((string) strrchr($class, '\\'), 1));
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function enqueue(array $step): array
    {
        $this->at($step);
        $class = 'Middag\Framework\Tests\Cases\Queue\App\src\\' . ucfirst($step['type']);
        $this->sent[$step['id']] = ['type' => $step['type'], 'at' => $step['at']];

        try {
            $this->connection->transaction(function () use ($class, $step): void {
                $this->bus->dispatch(new $class($step['id']));

                if ($step['undo'] ?? false) {
                    throw new Undone();
                }
            });
        } catch (Undone) {
            return ['job' => $step['id']];
        }

        return ['job' => $step['id'], 'created' => $this->row($step['id']) !== null];
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function claim(array $step): array
    {
        $this->at($step);
        $id = $step['id'];
        $before = $this->row($id);
        $worker = $this->consume($this->application());

        if ($worker->isSuspended()) {
            // The handler says which job reached it.
            if ($id !== $this->reached) {
                throw new LogicException("The worker took {$this->reached} in the place of {$id}.");
            }
            $this->workers[$id][] = $worker;

            return ['attempt' => ($before['retries'] ?? 0) + 1];
        }

        // Nothing began, and that is the answer of the library. Here it only has a name, by what is written of the job.
        return ['skip' => match (true) {
            $before === null, $before['failed'], $before['running'] => 'not_pending',
            $before['available_at'] > $step['at'] => 'not_due',
            $this->row($id)['error'] === DeliveryDeadlineException::class => 'deadline',
            default => null,
        }];
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function finish(array $step): array
    {
        $this->at($step);
        $before = $this->row($step['id']);
        $worker = $this->workers[$step['id']][$step['attempt'] - 1] ?? throw new LogicException('No worker took it.');
        $worker->resume($step);
        $after = $this->row($step['id'], $step['code'] ?? null);
        $warnings = $this->warnings->read();

        if ($before === $after && $before !== null) {
            // The library says nothing to the late worker. What the rule asks is that it changes nothing.
            return ['error' => 'job_claim_lost'];
        }

        if ($after === null || $after['failed']) {
            return ['status' => $after === null ? 'ended' : $this->get($step)['status']] + $warnings;
        }

        return ['status' => 'pending', 'available_at' => $after['available_at']] + $warnings;
    }

    /**
     * The worker that stays runs once for each job that lost its worker, or whose
     * total time is over. That is when the library notices them.
     *
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function recover(array $step): array
    {
        $this->at($step);
        $lost = [];

        foreach ($this->sent as $id => $sent) {
            $row = $this->row($id);

            if ($row === null || $row['failed'] || $row['running']) {
                continue;
            }

            $deadline = $sent['at'] + $this->type($sent['type'])['deadline'];

            if (!$row['taken'] && $step['at'] < $deadline) {
                continue;
            }

            if ($this->consume($this->survivor)->isSuspended()) {
                throw new LogicException("The work of {$id} began again, with no notice that it was lost or late.");
            }

            // The library wrote what became of it.
            if ($row['taken'] && in_array($this->row($id)['error'] ?? null, [LostDeliveryException::class, HeldDeliveryException::class], true)) {
                $lost[] = $id;
            }
        }

        return ['lost' => $lost] + $this->warnings->read();
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function get(array $step): array
    {
        $this->at($step);
        $row = $this->row($step['id']);

        if ($row === null) {
            return ['missing' => true];
        }

        // A person repeats it now: the command took it, and nobody else may.
        if ($row['repeated']) {
            return ['status' => 'running'];
        }

        if (!$row['failed']) {
            return [
                'status' => $row['running'] ? 'running' : 'pending',
                'outcome' => null,
                'attempts' => $row['retries'] + (int) $row['running'],
                'failures' => $row['retries'],
                'code' => $row['error'] === LostDeliveryException::class ? 'worker_lost' : null,
            ];
        }

        // The place of what failed keeps the class of the error, and never its text.
        $begun = $row['error'] === DeliveryDeadlineException::class ? 0 : 1;

        return match ($row['error']) {
            HeldDeliveryException::class => ['status' => 'held', 'outcome' => 'unknown', 'code' => 'worker_lost'],
            LostDeliveryException::class => ['status' => 'ended', 'outcome' => 'unknown', 'code' => 'worker_lost'],
            DeliveryDeadlineException::class => ['status' => 'ended', 'outcome' => 'failed', 'code' => 'deadline'],
            UnrecoverableMessageHandlingException::class => ['status' => 'ended', 'outcome' => 'refused'],
            default => ['status' => 'ended', 'outcome' => 'failed'],
        } + ['attempts' => $row['retries'] + $begun, 'failures' => $row['retries'] + $begun];
    }

    /**
     * Somebody writes in the table. `shell` is a name that is no class, and
     * `constructor` a class that does something when it is built.
     *
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function arrive(array $step): array
    {
        $type = match ($step['type']) {
            'constructor' => NotACommand::class,
            'shell' => 'shell',
            default => 'Middag\Framework\Tests\Cases\Queue\App\src\\' . ucfirst($step['type']),
        };
        as_enqueue_async_action('proof_messenger_envelope', [['id' => bin2hex(random_bytes(8)), 'origin' => 'action-scheduler', 'body' => '{"id":"' . $step['type'] . '"}', 'headers' => ['type' => $type], 'transport' => 'receipt', 'redelivery' => 0]], 'proof');
        $worker = $this->consume($this->application());
        $built = $worker->isSuspended() || NotACommand::$built > 0;

        if ($worker->isSuspended()) {
            $worker->resume(['result' => 'done']);
        }

        return ['built' => $built, 'failed' => $this->row($step['type'])['failed'] ?? false];
    }

    /** @return array<string, mixed> */
    private function type(string $name): array
    {
        return ($this->suite['types'][$name] ?? []) + $this->suite['type_defaults'];
    }

    /** @param array<string, mixed> $step */
    private function at(array $step): void
    {
        $now = CaseClock::START + $step['at'];
        $part = fmod(microtime(true), 1);
        // The database counts whole seconds, and a step near the end of one would fall in the next.
        if ($part > 0.7) {
            usleep((int) ((1 - $part) * 1_000_000) + 1_000);
        }
        // The second that passed while the case ran is not one of the case.
        $behind = $now - CaseClock::START - (time() - $this->began);
        ActionQueue::wait($behind - $this->waited);
        $this->waited = $behind;
        CaseClock::$now = $now;
    }

    /** What each type declares, in the options of the library. The total time and what to do with lost work are in its class. */
    private function application(): RunningApplication
    {
        $transports = ['failed' => new TransportOptions('doctrine://default?queue_name=failed')];

        foreach (self::TYPES as $name) {
            $type = $this->type($name);
            $waits = $type['retry'];
            // The transport offers a message again after this time, and not at it.
            $timeout = $type['timeout'] + $this->suite['lease_margin'] - 1;
            $transports[$name] = new TransportOptions(
                "doctrine://default?queue_name={$name}&redeliver_timeout={$timeout}",
                // The type that declares nothing takes the waits of the library. No random part: the case says the second.
                retryStrategy: $name === 'plain'
                    ? ['jitter' => 0.0]
                    : ['max_retries' => $type['max_failures'] - 1, 'delay' => $waits[0] * 1000, 'multiplier' => ($waits[1] ?? $waits[0]) / $waits[0], 'jitter' => 0.0],
            );
        }

        return Applications::start(
            projectDir: $this->folder,
            debug: false,
            authenticator: NoAuthenticator::None,
            accessDefault: AccessDefault::Public,
            environment: 'test',
            trustedHosts: ['^localhost$'],
            logger: $this->warnings,
            transports: $transports,
            failureTransport: 'failed',
            rateLimit: null,
        );
    }

    /** @return Fiber<mixed, mixed, mixed, mixed> suspended when the work began */
    private function consume(RunningApplication $application): Fiber
    {
        $worker = new Fiber(static fn () => ActionQueue::work());
        self::$kept[] = $worker;
        $this->reached = $worker->start();

        return $worker;
    }

    /** @param array<string, mixed> $arguments */
    private function command(RunningApplication $application, array $arguments): void
    {
        $console = $application->console();
        $console->setAutoExit(false);
        $console->setCatchExceptions(false);
        $output = new BufferedOutput();

        if ($console->run(new ArrayInput($arguments + ['--no-interaction' => true]), $output) !== 0) {
            throw new LogicException($output->fetch());
        }
    }

    /**
     * The row of a job, or null. The text of an error in it is a failure of Q-12.
     *
     * @return null|array{id: int, failed: bool, taken: bool, running: bool, available_at: int, repeated: bool, retries: int, error: null|string}
     */
    private function row(string $id, ?string $textOfTheError = null): ?array
    {
        foreach (ActionQueue::failures() as $row) {
            if ((json_decode($row['body'], true)['id'] ?? null) === $id) {
                return $this->state($row['body'], json_decode($row['headers'], true), $textOfTheError) + ['id' => (int) $row['id'], 'failed' => true, 'taken' => false, 'running' => false, 'available_at' => 0, 'repeated' => (int) $row['claimed_until'] > time()];
            }
        }

        foreach (ActionQueue::actions() as $action) {
            $argument = $action['argument'];

            if (in_array($action['status'], ['complete', 'canceled'], true) || (json_decode($argument['body'] ?? '', true)['id'] ?? null) !== $id) {
                continue;
            }

            $state = $this->state($argument['body'], $argument['headers'], $textOfTheError);
            $type = $this->type($this->sent[$id]['type'] ?? 'receipt');
            $taken = $action['status'] === 'in-progress';
            $seconds = CaseClock::$now - CaseClock::START;

            return [
                'id' => $action['id'],
                'failed' => false,
                'repeated' => false,
                'taken' => $taken,
                'running' => $taken && $action['began'] + $type['timeout'] + $this->suite['lease_margin'] > 0,
                'available_at' => $seconds + $action['due'],
                // A copy of what was lost says how many came before it.
                'retries' => max($state['retries'], $argument['redelivery']),
                'error' => $argument['redelivery'] > 0 ? LostDeliveryException::class : $state['error'],
            ];
        }

        return null;
    }

    /**
     * @param array<string, string> $headers
     *
     * @return array{retries: int, error: null|string}
     */
    private function state(string $body, array $headers, ?string $textOfTheError): array
    {
        if ($textOfTheError !== null && str_contains(json_encode($headers) . $body, $textOfTheError)) {
            throw new LogicException('The text of the error is kept in the row.');
        }

        $retries = json_decode($headers['X-Message-Stamp-redelivery'] ?? '[]', true);
        $errors = json_decode($headers['X-Message-Stamp-error-details'] ?? '[]', true);

        $error = end($errors) ?: [];

        // What WordPress lost has one class, and its text says why it is there.
        return ['retries' => max([0, ...array_column($retries, 'retryCount')]), 'error' => match (true) {
            ($error['exceptionMessage'] ?? null) === WpFailureRoute::HELD => HeldDeliveryException::class,
            ($error['exceptionMessage'] ?? null) === WpFailureRoute::LAST_LOST,
            str_starts_with($error['exceptionMessage'] ?? '', 'the delivery never completed') => LostDeliveryException::class,
            default => $error['exceptionClass'] ?? null,
        }];
    }
}
