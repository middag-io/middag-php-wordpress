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

use Middag\Framework\Bus\Console\RunRecurringCommand;
use Middag\WordPress\Bus\MessengerCommandRegistrar;
use Middag\WordPress\Bus\MessengerConsole;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\ServiceLocator;

/**
 * WP-010, rule 20.
 *
 * @internal
 */
#[CoversClass(MessengerCommandRegistrar::class)]
#[CoversClass(MessengerConsole::class)]
final class MessengerCommandRegistrarTest extends TestCase
{
    /** @var list<array{string, list<string>|string, bool}> */
    private static array $calls = [];

    protected function setUp(): void
    {
        self::$calls = [];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__wp_test_cli_commands'], $GLOBALS['__wp_test_cli_halt']);
    }

    #[Test]
    public function outsideWpCliNothingIsRegistered(): void
    {
        self::assertFalse(\defined('WP_CLI'));
        self::assertFalse($this->registrar()->register());
        self::assertArrayNotHasKey('__wp_test_cli_commands', $GLOBALS);
    }

    #[Test]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function registersUnderWpCliOnly(): void
    {
        \define('WP_CLI', true);

        self::assertTrue($this->registrar()->register());
        self::assertSame(['acme failed', 'acme recurring run'], array_keys($GLOBALS['__wp_test_cli_commands']));
        self::assertSame(['acme failed', 'acme recurring run'], $this->registrar()->commandNames());
    }

    #[Test]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function theOptionsWpCliParsedReachTheConsole(): void
    {
        \define('WP_CLI', true);
        $this->registrar()->register();

        $GLOBALS['__wp_test_cli_commands']['acme failed']['callable'](['retry', '12'], ['force' => true, 'transport' => 'failed']);

        self::assertSame([['messenger:failed:retry', ['12'], true]], self::$calls, 'without --force, retry would ask on a shell nobody reads');
        self::assertArrayNotHasKey('__wp_test_cli_halt', $GLOBALS);
    }

    #[Test]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function recurringRunNamesTheFrameworksCommandAndHaltsWithItsCode(): void
    {
        \define('WP_CLI', true);
        $this->registrar()->register();

        $GLOBALS['__wp_test_cli_commands']['acme recurring run']['callable'](['PruneCommand'], []);

        self::assertSame([[RunRecurringCommand::NAME, 'PruneCommand', false]], self::$calls);
        self::assertSame(Command::FAILURE, $GLOBALS['__wp_test_cli_halt'] ?? null);
    }

    #[Test]
    public function argvKeepsPositionalArgumentsThenOptions(): void
    {
        self::assertSame(['retry', '12', '--force', '--transport=failed'], MessengerCommandRegistrar::argv(['retry', 12], ['force' => true, 'transport' => 'failed', 'skipped' => false]));
    }

    /**
     * @param list<string>|string $arguments
     */
    public static function record(string $name, array|string $arguments, bool $force): void
    {
        self::$calls[] = [$name, $arguments, $force];
    }

    private function registrar(): MessengerCommandRegistrar
    {
        $retry = new class('messenger:failed:retry') extends Command {
            protected function configure(): void
            {
                $this->addArgument('id', InputArgument::IS_ARRAY)
                    ->addOption('force', null, InputOption::VALUE_NONE)
                    ->addOption('transport', null, InputOption::VALUE_REQUIRED);
            }

            protected function execute(InputInterface $input, OutputInterface $output): int
            {
                MessengerCommandRegistrarTest::record('messenger:failed:retry', $input->getArgument('id'), (bool) $input->getOption('force'));

                return Command::SUCCESS;
            }
        };
        $run = new class(RunRecurringCommand::NAME) extends Command {
            protected function configure(): void
            {
                $this->addArgument(RunRecurringCommand::ARGUMENT, InputArgument::REQUIRED);
            }

            protected function execute(InputInterface $input, OutputInterface $output): int
            {
                MessengerCommandRegistrarTest::record(RunRecurringCommand::NAME, (string) $input->getArgument(RunRecurringCommand::ARGUMENT), false);

                return Command::FAILURE;
            }
        };

        return new MessengerCommandRegistrar(new MessengerConsole(new ServiceLocator([
            'messenger:failed:retry' => static fn (): Command => $retry,
            RunRecurringCommand::NAME => static fn (): Command => $run,
        ])), 'acme');
    }
}
