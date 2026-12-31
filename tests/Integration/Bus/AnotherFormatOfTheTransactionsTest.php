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

use Middag\Framework\Database\Contract\TransactionManagerInterface;
use Middag\WordPress\Database\WpdbConnectionAdapter;
use Middag\WordPress\Database\WpTableNames;
use Middag\WordPress\Database\WpTransactionManager;
use Middag\WordPress\Exception\WordPressDatabaseException;
use Middag\WordPress\Exception\WpTransactionOpenException;
use Middag\WordPress\Http\Session\WpSessionGarbageCollector;
use Middag\WordPress\Http\Session\WpSessionStorage;
use Middag\WordPress\Tests\Integration\Bus\Fixture\QueueFixtureKernel;
use Middag\WordPress\Tests\Integration\Bus\Fixture\UserProbeCommand;
use Middag\WordPress\Tests\Integration\Bus\Fixture\UserProbeHandler;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\NullLogger;

/**
 * What goes on working in a plugin while another one keeps the transactions of
 * the site in a format that this version does not know: its activation, its
 * queue, the sweep of its sessions and its writes. Only a transaction is
 * refused.
 *
 * @internal
 */
final class AnotherFormatOfTheTransactionsTest extends MessengerIntegrationTestCase
{
    private mixed $state;

    protected function setUp(): void
    {
        $this->state = $GLOBALS['wpdb']->middaglib_transaction_state ?? null;
        parent::setUp();
    }

    protected function tearDown(): void
    {
        $GLOBALS['wpdb']->middaglib_transaction_state = $this->state;
        parent::tearDown();
    }

    #[Test]
    public function besideAnOlderFormatOnlyTheTransactionIsRefused(): void
    {
        $GLOBALS['wpdb']->middaglib_transaction_state = (object) ['version' => 1, 'depth' => 0, 'ended' => false];
        $this->bootPlugin();

        self::assertNotNull($GLOBALS['wpdb']->get_var("SHOW TABLES LIKE '{$GLOBALS['wpdb']->prefix}" . QueueFixtureKernel::FAILURE_TABLE . "'"), 'the activation made the table');
        $this->theQueueAndTheSweepWork();
        self::assertGreaterThan(0, $this->connection()->insert('messenger_failures_probe', ['label' => 'x']));
        $this->aTransactionIsRefused();
    }

    /** Something may be open there: the tables do not change, and a write could be saved alone. */
    #[Test]
    public function besideOneThatCannotBeReadTheTablesAndTheWritesWaitToo(): void
    {
        $this->bootPlugin();
        delete_option('queue_it_schema_version');
        $GLOBALS['wpdb']->middaglib_transaction_state = 'x';
        $this->forgetThePlugin();

        try {
            QueueFixtureKernel::activate();
            self::fail('The tables changed.');
        } catch (WpTransactionOpenException) {
            self::assertFalse(get_option('queue_it_schema_version'));
        }

        QueueFixtureKernel::init();
        QueueFixtureKernel::container();
        $this->theQueueAndTheSweepWork();
        $this->aTransactionIsRefused();
        $this->expectException(WordPressDatabaseException::class);
        $this->expectExceptionMessage('The write is refused');

        $this->connection()->insert('messenger_failures_probe', ['label' => 'x']);
    }

    private function theQueueAndTheSweepWork(): void
    {
        $this->bus()->dispatch(new UserProbeCommand('ok'));
        [$action] = self::actions();
        self::runAction($action);
        self::assertSame(['ok'], array_column(UserProbeHandler::$runs, 0));

        $session = WpSessionStorage::transientName(QueueFixtureKernel::COMPONENT, str_repeat('a', 40));
        set_transient($session, '{}', 3600);
        update_option('_transient_timeout_' . $session, time() - 60);
        do_action(WpSessionGarbageCollector::hookFor(QueueFixtureKernel::COMPONENT));
        self::assertNull($GLOBALS['wpdb']->get_var("SELECT option_name FROM {$GLOBALS['wpdb']->options} WHERE option_name = '_transient_{$session}'"), 'the sweep took the old session');
        self::assertSame('', $GLOBALS['wpdb']->last_error);
    }

    private function aTransactionIsRefused(): void
    {
        $manager = new WpTransactionManager($this->connection(), new NullLogger());
        self::assertInstanceOf(TransactionManagerInterface::class, $manager);
        $failure = $manager->executeGraceful(static fn (): null => null);

        self::assertInstanceOf(WordPressDatabaseException::class, $failure);
        self::assertStringContainsString('cannot save together', $failure->getMessage());
    }

    private function connection(): WpdbConnectionAdapter
    {
        global $wpdb;

        $wpdb->query("CREATE TEMPORARY TABLE IF NOT EXISTS {$wpdb->prefix}queue_it_messenger_failures_probe (id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, label VARCHAR(20) NOT NULL)");

        return new WpdbConnectionAdapter($wpdb, new WpTableNames($wpdb, 'queue_it_'), null, QueueFixtureKernel::COMPONENT);
    }
}
