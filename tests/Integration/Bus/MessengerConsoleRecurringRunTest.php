<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Bus;

use Middag\Framework\Bus\Console\RunRecurringCommand;
use Middag\Framework\Bus\Schedule\RecurrenceKind;
use Middag\Framework\Bus\Schedule\RecurringCommandCatalog;
use Middag\Framework\Bus\Schedule\RecurringCommandDeclaration;
use Middag\WordPress\Bus\MessengerConsole;
use Middag\WordPress\Tests\Bus\Fixture\Recurring\PruneCommand;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;

/**
 * WP-010, rule 19: `middag:recurring:run` over a real WordPress user.
 *
 * @internal
 */
#[CoversClass(MessengerConsole::class)]
final class MessengerConsoleRecurringRunTest extends TestCase
{
    /** @var list<array{object, int, bool}> */
    private array $dispatched = [];

    protected function tearDown(): void
    {
        wp_set_current_user(0);
    }

    #[Test]
    public function aRecurringCommandRunsNowWithNoUserAndTheShellsUserIsRestored(): void
    {
        wp_set_current_user(1);
        $output = new BufferedOutput();

        self::assertSame(Command::SUCCESS, $this->console()->run([RunRecurringCommand::NAME, 'PruneCommand'], $output));

        self::assertCount(1, $this->dispatched);
        [$message, $user, $received] = $this->dispatched[0];
        self::assertEquals(new PruneCommand('weekly'), $message);
        self::assertSame(0, $user, 'a recurring command is a system callback, as on a tick');
        self::assertTrue($received, 'handled in this process, never sent to a transport');
        self::assertSame(1, get_current_user_id(), 'the user of the shell is restored');
        self::assertStringContainsString('Ran ' . PruneCommand::class, $output->fetch());
    }

    #[Test]
    public function anUnknownRecurringCommandFailsAndRestoresTheUser(): void
    {
        wp_set_current_user(1);

        self::assertSame(Command::FAILURE, $this->console()->run([RunRecurringCommand::NAME, 'Missing'], new BufferedOutput()));

        self::assertSame([], $this->dispatched);
        self::assertSame(1, get_current_user_id());
    }

    private function console(): MessengerConsole
    {
        $dispatched = &$this->dispatched;
        $bus = new class($dispatched) implements MessageBusInterface {
            /** @param list<array{object, int, bool}> $dispatched */
            public function __construct(private array &$dispatched) {}

            public function dispatch(object $message, array $stamps = []): Envelope
            {
                $received = false;

                foreach ($stamps as $stamp) {
                    $received = $received || $stamp instanceof ReceivedStamp;
                }

                $this->dispatched[] = [$message, get_current_user_id(), $received];

                return new Envelope($message, $stamps);
            }
        };
        $catalog = new RecurringCommandCatalog([new RecurringCommandDeclaration(PruneCommand::class, 'default', RecurrenceKind::Frequency, frequency: 600, arguments: ['scope' => 'weekly'])]);

        return new MessengerConsole(new ServiceLocator([
            RunRecurringCommand::NAME => static fn (): Command => new RunRecurringCommand($catalog, $bus),
        ]));
    }
}
