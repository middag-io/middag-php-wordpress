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

use InvalidArgumentException;
use Middag\Framework\Bus\Console\RunRecurringCommand;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\ServiceLocator;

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

    private const array FAILED = ['show', 'retry', 'remove'];

    /**
     * @param ServiceLocator<Command> $commands the commands by name; a plugin without a failure transport or a bus has fewer
     */
    public function __construct(
        private ServiceLocator $commands,
    ) {}

    /**
     * @return list<string> the names of the commands this plugin has
     */
    public function names(): array
    {
        return array_keys($this->commands->getProvidedServices());
    }

    /**
     * @param list<string> $argv the command (a name of {@see names()}, or `show`, `retry` or `remove` for `messenger:failed:*`) and its arguments
     *
     * @return int the exit code
     *
     * @throws InvalidArgumentException for a command the plugin does not have
     */
    public function run(array $argv, OutputInterface $output): int
    {
        $name = array_shift($argv) ?? 'show';
        $name = \in_array($name, self::FAILED, true) ? self::FAILED_PREFIX . $name : $name;

        if (!\in_array($name, $this->names(), true)) {
            throw new InvalidArgumentException(sprintf('The messenger console of the plugin runs %s; "%s" given.', implode(', ', $this->names()) ?: 'no command', $name));
        }

        $application = new Application();
        $application->setAutoExit(false);
        $application->setCatchExceptions(false);
        $application->addCommands([$this->commands->get($name)]);

        $input = new ArgvInput(['console', $name, ...$argv]);

        if ($name !== RunRecurringCommand::NAME) {
            return $application->run($input, $output);
        }

        $previous = wp_get_current_user()->ID;
        wp_set_current_user(0);

        try {
            return $application->run($input, $output);
        } finally {
            wp_set_current_user($previous);
        }
    }
}
