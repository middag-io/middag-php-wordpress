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
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Messenger\Command\FailedMessagesRemoveCommand;
use Symfony\Component\Messenger\Command\FailedMessagesRetryCommand;
use Symfony\Component\Messenger\Command\FailedMessagesShowCommand;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Symfony's `messenger:failed:show`, `messenger:failed:retry` and
 * `messenger:failed:remove` over the product's failure transport (WP-010,
 * rule 19), so a retry runs the message through a Symfony Worker on the
 * product's bus, where {@see WpUserContextMiddleware} runs it as its user.
 *
 * The retry reads a claiming copy of {@see WpFailureTransport}: each row it
 * takes is claimed first, so two operators retrying at once never run the
 * same message twice.
 *
 * @api
 */
final readonly class FailedMessagesConsole
{
    private const array COMMANDS = ['show', 'retry', 'remove'];

    /**
     * @param ContainerInterface $failureTransports the receivers by transport name (`messenger.receiver_locator`)
     */
    public function __construct(
        private ?string $failureTransport,
        private ContainerInterface $failureTransports,
        private MessageBusInterface $bus,
        private EventDispatcherInterface $dispatcher,
        private ?LoggerInterface $logger = null,
    ) {}

    /**
     * @param list<string> $argv the command (`show`, `retry`, `remove` or the `messenger:failed:` name) and its arguments
     *
     * @return int the exit code
     *
     * @throws InvalidArgumentException for another command
     */
    public function run(array $argv, OutputInterface $output): int
    {
        $name = array_shift($argv) ?? 'show';
        $name = str_starts_with($name, 'messenger:failed:') ? substr($name, \strlen('messenger:failed:')) : $name;

        if (!\in_array($name, self::COMMANDS, true) || $this->failureTransport === null) {
            throw new InvalidArgumentException(sprintf('The failed messages console runs %s over a configured failure transport; "%s" given.', implode(', ', self::COMMANDS), $name));
        }

        $transport = $this->failureTransports->get($this->failureTransport);
        $reading = $name === 'retry' && $transport instanceof WpFailureTransport ? $transport->claiming() : $transport;
        $locator = new ServiceLocator([$this->failureTransport => static fn (): mixed => $reading]);

        $application = new Application();
        $application->setAutoExit(false);
        $application->setCatchExceptions(false);
        $application->addCommands([
            new FailedMessagesShowCommand($this->failureTransport, $locator),
            new FailedMessagesRetryCommand($this->failureTransport, $locator, $this->bus, $this->dispatcher, $this->logger),
            new FailedMessagesRemoveCommand($this->failureTransport, $locator),
        ]);

        return $application->run(new ArgvInput(['console', 'messenger:failed:' . $name, ...$argv]), $output);
    }
}
