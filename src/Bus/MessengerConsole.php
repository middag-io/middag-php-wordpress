<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Bus;

use Middag\Framework\Bus\Console\RunRecurringCommand;
use Middag\Framework\Logging\Contract\SecretRedactorInterface;
use Middag\Framework\Logging\RedactingLogger;
use Middag\Framework\Logging\Redactor\DefaultSecretRedactor;
use Middag\WordPress\Http\WpRequestId;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Stringable;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Exception\ExceptionInterface;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Throwable;

/**
 * The messenger commands of a plugin for an operator shell (WP-010, rules 19
 * and 20): Symfony's `messenger:failed:show`, `messenger:failed:retry` and
 * `messenger:failed:remove` over the failure transport, and the framework's
 * {@see RunRecurringCommand}. The commands are the framework's services, wired at
 * compile as FrameworkBundle wires them, so a retry runs the message through a
 * Symfony Worker on the plugin's bus, where {@see WpUserContextMiddleware} runs
 * it as its user.
 *
 * The failed-message commands read the factory's {@see WpFailureTransport},
 * which claims each row it returns, so two operators retrying at once never
 * run the same message twice. {@see RunRecurringCommand} handles the command now,
 * with no current user, as a tick of {@see WpRecurringScheduler} would, and
 * restores the user of the shell.
 *
 * @api
 */
final readonly class MessengerConsole
{
    public const string FAILED_PREFIX = 'messenger:failed:';

    /** The exit code of a wrong call. */
    public const int USAGE = Command::INVALID;

    /** The exit code of a command that was refused and did nothing, also over a run that did not end. */
    public const int REFUSED = 3;

    private const array FAILED = ['show', 'retry', 'remove'];

    /** The commands that ask before they act. */
    private const array ASKS = [self::FAILED_PREFIX . 'retry', self::FAILED_PREFIX . 'remove'];

    /**
     * @param ServiceLocator<Command>       $commands   the commands by name; a plugin without a failure transport or a bus has fewer
     * @param LoggerInterface               $logger     receives the detail of an error, which the terminal does not show
     * @param null|SecretRedactorInterface  $redactor   hides the known secrets in the text of an error; null uses the framework's list
     * @param null|EventDispatcherInterface $dispatcher the one of the worker that a retry runs, so a message that fails again gives 1
     * @param null|bool                     $terminal   @internal whether a person is at the terminal, for tests; null asks the process
     */
    public function __construct(
        private ServiceLocator $commands,
        private LoggerInterface $logger,
        private ?SecretRedactorInterface $redactor = null,
        private ?bool $terminal = null,
        private ?EventDispatcherInterface $dispatcher = null,
    ) {}

    /**
     * @return list<string> the names of the commands this plugin has
     */
    public function names(): array
    {
        return array_keys($this->commands->getProvidedServices());
    }

    /**
     * Runs one command and answers its exit code. It throws nothing that the
     * command or the call caused. What the command says to the person goes to the
     * error output; of an unexpected error, only its type and the id of the line of
     * the log that has the detail.
     *
     * - 0: it worked, or the person answered no.
     * - 1: it ran and failed, a message that `retry` ran and that failed again included.
     * - 2: the call is wrong (an unknown command or option, a missing argument).
     * - 3: it was refused: `retry` and `remove` ask first, nobody is at the
     *   terminal to answer, and `--force` was not given; or
     *   the recurring command that was asked for has a run that did not end.
     *
     * The log of a recurring command run by hand says who asked: what `--by` gives,
     * else the id of the WordPress user of the shell (`wp --user`), else the
     * system account.
     *
     * @param list<string> $argv the command (a name of {@see names()}, or `show`, `retry` or `remove` for `messenger:failed:*`) and its arguments
     *
     * @return int the exit code
     */
    public function run(array $argv, OutputInterface $output): int
    {
        $errors = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
        $name = array_shift($argv) ?? 'show';
        $name = \in_array($name, self::FAILED, true) ? self::FAILED_PREFIX . $name : $name;

        if (!\in_array($name, $this->names(), true)) {
            return $this->fail($errors, self::USAGE, sprintf('Unknown command: %s. The plugin has %s.', $name, implode(', ', $this->names()) ?: 'no command'));
        }

        $application = new Application();
        $application->setAutoExit(false);
        $application->setCatchExceptions(false);

        // The events of Symfony's console reach the listeners of the plugin, and the
        // report of an unexpected error is one of them.
        if ($this->dispatcher instanceof EventDispatcherInterface) {
            $application->setDispatcher($this->dispatcher);
        }

        try {
            $command = $this->commands->get($name);
        } catch (Throwable $throwable) {
            return $this->unexpected($errors, $name, $throwable);
        }

        $application->addCommands([$command]);
        $previous = wp_get_current_user()->ID;
        // First, so a `--by` of the call wins.
        $by = $name === RunRecurringCommand::NAME && $previous > 0 ? ['--' . RunRecurringCommand::BY . '=user ' . $previous] : [];
        $input = new ArgvInput(['console', $name, ...$by, ...$argv]);

        // The call is read before anything runs, so an error of the call is
        // never taken for an error of the command.
        try {
            $general = $application->getDefinition();
            $own = $command->getNativeDefinition();
            $input->bind(new InputDefinition([...$general->getArguments(), ...$own->getArguments(), ...$general->getOptions(), ...$own->getOptions()]));
            $input->validate();
        } catch (ExceptionInterface $exception) {
            return $this->fail($errors, self::USAGE, $exception->getMessage());
        }

        $asks = !$input->getOption('help') && !$input->getOption('version') && \in_array($name, self::ASKS, true) && $input->hasOption('force') && !$input->getOption('force');

        if ($asks && ($input->getOption('no-interaction') || !($this->terminal ?? self::hasTerminal()))) {
            return $this->fail($errors, self::REFUSED, 'Nobody is at the terminal to answer. Confirm with --force.');
        }

        $failed = 0;
        $count = static function (WorkerMessageFailedEvent $event) use (&$failed): void {
            ++$failed;
        };
        $this->dispatcher?->addListener(WorkerMessageFailedEvent::class, $count);

        try {
            if ($name === RunRecurringCommand::NAME) {
                wp_set_current_user(0);
            }

            $code = $application->run($input, $output);

            if ($code === Command::SUCCESS && $failed > 0) {
                return $this->fail($errors, Command::FAILURE, sprintf('%d message(s) failed again. Each one stays in the failure table, with another id, and `show` lists it when its wait ends.', $failed));
            }

            return $code;
        } catch (ExceptionInterface $exception) {
            // What the command itself says to the person, such as an id that is not there.
            return $this->fail($errors, Command::FAILURE, $exception->getMessage() === '' ? $exception::class : $exception->getMessage());
        } catch (Throwable $throwable) {
            return $this->unexpected($errors, $name, $throwable);
        } finally {
            $this->dispatcher?->removeListener(WorkerMessageFailedEvent::class, $count);

            if ($name === RunRecurringCommand::NAME) {
                wp_set_current_user($previous);
            }
        }
    }

    /**
     * The text of an unexpected error can hold what a person wrote, or a secret
     * with no known form, so the person reads its type and where the detail is.
     */
    private function unexpected(OutputInterface $errors, string $name, Throwable $throwable): int
    {
        $id = WpRequestId::current();
        $this->logger->error('The command {command} failed.', ['command' => $name, 'exception' => $throwable]);

        return $this->fail($errors, Command::FAILURE, sprintf('The command failed: %s. The log has the detail, under the request %s.', get_debug_type($throwable), $id));
    }

    private static function hasTerminal(): bool
    {
        return \defined('STDIN') && \is_resource(STDIN) && stream_isatty(STDIN);
    }

    /**
     * Writes why, as it is: the text of an error is never read as a format.
     */
    private function fail(OutputInterface $errors, int $code, string $why): int
    {
        $line = new class($errors) extends AbstractLogger {
            public function __construct(private readonly OutputInterface $output) {}

            public function log($level, string|Stringable $message, array $context = []): void
            {
                $this->output->writeln((string) $message, OutputInterface::OUTPUT_RAW);
            }
        };
        // The text loses its secrets on the way, as a line of the log does.
        (new RedactingLogger($line, $this->redactor ?? new DefaultSecretRedactor()))->error($why);

        return $code;
    }
}
