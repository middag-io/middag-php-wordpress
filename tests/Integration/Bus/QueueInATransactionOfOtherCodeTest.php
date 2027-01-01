<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Bus;

use Middag\Framework\Bus\Command\CommandSerializer;
use Middag\Framework\Database\Contract\ConnectionAdapterInterface;
use Middag\WordPress\Bus\WpActionSchedulerTransport;
use Middag\WordPress\Bus\WpMessengerHooks;
use Middag\WordPress\Tests\Integration\Bus\Fixture\QueueFixtureKernel;
use Middag\WordPress\Tests\Integration\Bus\Fixture\UserProbeCommand;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Messenger\Envelope;
use wpdb;

/**
 * A message is in the same database, so it is saved or undone with the
 * transaction that other code opened, on Action Scheduler and on WP-Cron: that
 * is why the queue is the way there. What is saved is read on another connection.
 *
 * @internal
 */
final class QueueInATransactionOfOtherCodeTest extends MessengerIntegrationTestCase
{
    #[Test]
    #[DataProvider('queues')]
    public function theMessageIsSavedOrUndoneWithIt(bool $actionScheduler, bool $save): void
    {
        global $wpdb;

        $this->bootPlugin();
        $hook = WpMessengerHooks::hookFor(QueueFixtureKernel::COMPONENT);
        $transport = new WpActionSchedulerTransport('async', $hook, QueueFixtureKernel::COMPONENT, new CommandSerializer(), $actionScheduler);
        $connection = QueueFixtureKernel::get(ConnectionAdapterInterface::class);
        self::assertInstanceOf(ConnectionAdapterInterface::class, $connection);
        $before = $this->messages($actionScheduler, $hook);

        $wpdb->query('START TRANSACTION');
        $connection->transaction(static fn (): Envelope => $transport->send(new Envelope(new UserProbeCommand('x'))));
        self::assertSame($before, $this->messages($actionScheduler, $hook), 'nobody sees it before their end');
        $wpdb->query($save ? 'COMMIT' : 'ROLLBACK');

        // What this process writes in the queue later does not bring it back.
        wp_schedule_single_event(time() + 900, 'middaglib_other_event');
        $after = $this->messages($actionScheduler, $hook);
        wp_unschedule_hook('middaglib_other_event');

        self::assertSame($save, $after > $before);
        self::assertSame($save ? $after : $before, $after);
    }

    /** @return iterable<string, array{bool, bool}> */
    public static function queues(): iterable
    {
        yield 'Action Scheduler, they save' => [true, true];

        yield 'Action Scheduler, they undo' => [true, false];

        yield 'WP-Cron, they save' => [false, true];

        yield 'WP-Cron, they undo' => [false, false];
    }

    private function messages(bool $actionScheduler, string $hook): int
    {
        global $wpdb;

        $reader = new wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);

        try {
            if ($actionScheduler) {
                return (int) $reader->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}actionscheduler_actions WHERE hook = '{$hook}' AND status = 'pending'");
            }

            return array_sum(array_map(static fn (mixed $events): int => \is_array($events) ? \count($events[$hook] ?? []) : 0, (array) unserialize((string) $reader->get_var("SELECT option_value FROM {$wpdb->options} WHERE option_name = 'cron'"))));
        } finally {
            $reader->close();
        }
    }
}
