<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Bus;

use Middag\WordPress\Bus\MessengerConsole;
use Middag\WordPress\Http\WpRequestId;
use Middag\WordPress\Tests\Bus\Fixture\RecordingLogger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleErrorEvent;
use Symfony\Component\Console\Exception\InvalidArgumentException;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * WP-010, rule 19: the exit codes of the console, and who confirms.
 *
 * @internal
 */
final class MessengerConsoleExitCodeTest extends TestCase
{
    private int $ran = 0;

    private RecordingLogger $logger;

    protected function setUp(): void
    {
        $this->logger = new RecordingLogger();
    }

    /**
     * @param list<string> $argv
     */
    #[Test]
    #[DataProvider('wrongCalls')]
    public function aWrongCallAnswersTwoSaysWhatAndRunsNothing(array $argv, string $says): void
    {
        [$code, $text] = $this->call($argv);

        self::assertSame(MessengerConsole::USAGE, $code);
        self::assertSame(2, $code);
        self::assertStringContainsString($says, $text);
        self::assertStringNotContainsString('k-111', $text);
        self::assertSame(0, $this->ran);
    }

    /**
     * @return iterable<string, array{list<string>, string}>
     */
    public static function wrongCalls(): iterable
    {
        yield 'an unknown command' => [['messenger:failed:shw'], 'Unknown command: messenger:failed:shw'];

        yield 'an unknown option' => [['remove', '1', '--al'], '"--al" option does not exist'];

        yield 'a missing argument' => [['remove'], 'missing: "id"'];

        yield 'a secret as an option' => [['remove', '1', '--key=k-111'], '"--key" option does not exist'];
    }

    #[Test]
    public function withNoTerminalItRefusesAndNamesTheOption(): void
    {
        [$code, $text] = $this->call(['remove', '1']);
        self::assertSame(MessengerConsole::REFUSED, $code);
        self::assertSame(3, $code);
        self::assertStringContainsString('--force', $text);
        self::assertSame(0, $this->ran);

        self::assertSame(3, $this->call(['remove', '1', '-n'], terminal: true)[0], '"no interaction" is never a yes');
        self::assertSame(0, $this->ran);

        self::assertSame(0, $this->call(['remove', '1', '--force'])[0], 'the option confirms');
        self::assertSame(1, $this->ran);

        self::assertSame(0, $this->call(['remove', '1'], terminal: true)[0], 'in a terminal the command asks by itself');
        self::assertSame(2, $this->ran);
    }

    #[Test]
    public function helpNeedsNoConfirmation(): void
    {
        [$code, $text] = $this->call(['remove', '1', '--help']);

        self::assertSame(0, $code);
        self::assertStringContainsString('messenger:failed:remove', $text);
        self::assertSame(0, $this->ran);
    }

    #[Test]
    public function ofACommandThatFailsTheTerminalShowsTheTypeAndTheLogHasTheDetail(): void
    {
        [$code, $text] = $this->call(['remove', '7', '--force']);

        self::assertSame(1, $code);
        self::assertStringContainsString('RuntimeException', $text);
        self::assertStringContainsString(WpRequestId::current(), $text);
        self::assertStringNotContainsString('refused message', $text);
        self::assertCount(1, $this->logger->lines('error'));
        self::assertInstanceOf(RuntimeException::class, $this->logger->records[0]['context']['exception'] ?? null);
    }

    #[Test]
    public function whatTheCommandSaysToThePersonIsShown(): void
    {
        [$code, $text] = $this->call(['remove', '8', '--force']);

        self::assertSame(1, $code);
        self::assertStringContainsString('There is no message 8.', $text);
        self::assertSame([], $this->logger->records);
    }

    #[Test]
    public function aCommandThatCannotBeBuiltAnswersAsOneThatFails(): void
    {
        $output = new BufferedOutput();
        $console = new MessengerConsole(new ServiceLocator(['messenger:failed:show' => static fn (): never => throw new class('password=k-111') extends RuntimeException {}]), $this->logger);

        self::assertSame(1, $console->run(['show'], $output));
        $text = $output->fetch();
        self::assertStringNotContainsString('k-111', $text);
        self::assertStringNotContainsString(__DIR__, $text, 'the name of a class with no name has the path of its file');
        self::assertCount(1, $this->logger->lines('error'));
    }

    #[Test]
    public function anErrorOfACommandReachesTheListenersOfThePluginAndAWrongCallDoesNot(): void
    {
        $command = new class('messenger:failed:show') extends Command {
            protected function execute(InputInterface $input, OutputInterface $output): int
            {
                throw new RuntimeException('the table is gone');
            }
        };
        $errors = [];
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(ConsoleEvents::ERROR, static function (ConsoleErrorEvent $event) use (&$errors): void {
            $errors[] = $event->getError()->getMessage();
        });
        $console = new MessengerConsole(new ServiceLocator(['messenger:failed:show' => static fn (): Command => $command]), $this->logger, dispatcher: $dispatcher);

        self::assertSame(2, $console->run(['show', '--nothing'], new BufferedOutput()));
        self::assertSame([], $errors);
        self::assertSame(1, $console->run(['show'], new BufferedOutput()));
        self::assertSame(['the table is gone'], $errors);
    }

    /**
     * @param list<string> $argv
     *
     * @return array{int, string}
     */
    private function call(array $argv, bool $terminal = false): array
    {
        $ran = &$this->ran;
        $remove = new class($ran) extends Command {
            public function __construct(private int &$ran)
            {
                parent::__construct(MessengerConsole::FAILED_PREFIX . 'remove');
            }

            protected function configure(): void
            {
                $this->addArgument('id', InputArgument::REQUIRED)->addOption('force', null, InputOption::VALUE_NONE);
            }

            protected function execute(InputInterface $input, OutputInterface $output): int
            {
                ++$this->ran;

                if ($input->getArgument('id') === '7') {
                    throw new RuntimeException('The server <mail.example> refused message 7: password=k-111');
                }

                if ($input->getArgument('id') === '8') {
                    throw new InvalidArgumentException('There is no message 8.');
                }

                return Command::SUCCESS;
            }
        };
        $output = new BufferedOutput();
        $code = (new MessengerConsole(new ServiceLocator([MessengerConsole::FAILED_PREFIX . 'remove' => static fn (): Command => $remove]), $this->logger, terminal: $terminal))->run($argv, $output);

        return [$code, $output->fetch()];
    }
}
