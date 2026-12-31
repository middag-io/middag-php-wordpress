<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Database;

use Middag\WordPress\Database\WpdbConnectionAdapter;
use Middag\WordPress\Database\WpTableNames;
use Middag\WordPress\Exception\WordPressDatabaseException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use stdClass;
use wpdb;

/**
 * wpdb reconnects on its own when the server dropped the session (error
 * 2006, or an empty handle) and runs the statement again on the new one,
 * where no transaction is open. The adapter records the session at
 * `START TRANSACTION`, and a statement it sends in the transaction on
 * another session ends the transaction: the outer boundary never reports
 * a commit.
 *
 * @internal
 */
final class WpdbReconnectInTransactionTest extends TestCase
{
    #[Test]
    public function aWriteOnANewSessionEndsTheTransaction(): void
    {
        $wpdb = $this->session();
        $adapter = new WpdbConnectionAdapter($wpdb, new WpTableNames($wpdb, ''));

        try {
            $adapter->transaction(static function (WpdbConnectionAdapter $connection) use ($wpdb): void {
                $connection->execute('INSERT INTO wp_t (a) VALUES (1)');
                $wpdb->session = 8;
                $connection->execute('INSERT INTO wp_t (a) VALUES (2)');
            });
            self::fail('A write on a new session was reported as committed.');
        } catch (WordPressDatabaseException $wordPressDatabaseException) {
            self::assertStringContainsString('ended by the server', $wordPressDatabaseException->getMessage());
        }

        self::assertSame(0, $adapter->transactionDepth());
        self::assertNotContains('COMMIT', $wpdb->statements());
    }

    #[Test]
    public function aCommitOnANewSessionIsNeverReportedAsCommitted(): void
    {
        // The session was dropped by a statement the adapter did not send:
        // a write of WordPress itself, run by a hook inside the boundary.
        $wpdb = $this->session();
        $adapter = new WpdbConnectionAdapter($wpdb, new WpTableNames($wpdb, ''));

        try {
            $adapter->transaction(static function () use ($wpdb): void {
                $wpdb->session = 8;
            });
            self::fail('The outer boundary reported a commit on a new session.');
        } catch (WordPressDatabaseException $wordPressDatabaseException) {
            self::assertStringContainsString('ended by the server', $wordPressDatabaseException->getMessage());
        }

        self::assertNotContains('COMMIT', $wpdb->statements());
    }

    #[Test]
    public function theSessionIsCheckedAfterTheCommitToo(): void
    {
        // The commit itself met the dropped session: wpdb reconnected and
        // ran COMMIT on the new session, where it succeeds and commits nothing.
        $wpdb = $this->session(static fn (string $query): ?int => $query === 'COMMIT' ? 8 : null);
        $adapter = new WpdbConnectionAdapter($wpdb, new WpTableNames($wpdb, ''));

        $this->expectException(WordPressDatabaseException::class);
        $this->expectExceptionMessage('ended by the server');

        $adapter->transaction(static fn (): null => null);
    }

    #[Test]
    public function aNestedBoundaryOnANewSessionEndsTheTransaction(): void
    {
        $wpdb = $this->session();
        $adapter = new WpdbConnectionAdapter($wpdb, new WpTableNames($wpdb, ''));

        try {
            $adapter->transaction(static function (WpdbConnectionAdapter $connection) use ($wpdb): void {
                $wpdb->session = 8;

                try {
                    $connection->transaction(static fn (): null => null);
                    self::fail('A savepoint opened on a new session.');
                } catch (WordPressDatabaseException) {
                    // Caught by the outer work, which goes on.
                }
            });
            self::fail('The outer boundary committed after the session changed.');
        } catch (WordPressDatabaseException $wordPressDatabaseException) {
            self::assertStringContainsString('ended by the server', $wordPressDatabaseException->getMessage());
        }

        self::assertNotContains('SAVEPOINT wp_adapter_sp_1', $wpdb->statements());
        self::assertNotContains('COMMIT', $wpdb->statements());
    }

    #[Test]
    public function theSameSessionCommits(): void
    {
        $wpdb = $this->session();
        $adapter = new WpdbConnectionAdapter($wpdb, new WpTableNames($wpdb, ''));

        $adapter->transaction(static function (WpdbConnectionAdapter $connection): void {
            $connection->execute('INSERT INTO wp_t (a) VALUES (1)');
            $connection->transaction(static fn (): null => null);
        });

        self::assertSame(['START TRANSACTION', 'SAVEPOINT wp_adapter_sp_0', 'INSERT INTO wp_t (a) VALUES (1)', 'SAVEPOINT wp_adapter_sp_1', 'RELEASE SAVEPOINT wp_adapter_sp_1', 'RELEASE SAVEPOINT wp_adapter_sp_0', 'COMMIT'], $wpdb->statements());
    }

    /**
     * A wpdb whose handle is not a mysqli one, as a drop-in may keep, so the
     * adapter asks `SELECT CONNECTION_ID()`, answered with the session; `$reconnect` may move it to another session when a
     * statement runs.
     *
     * @param null|callable(string): ?int $reconnect
     */
    private function session(?callable $reconnect = null): object
    {
        return new class($reconnect) extends wpdb {
            public int $session = 7;

            protected object $dbh;

            /** @var null|callable(string): ?int */
            private $reconnect;

            public function __construct(?callable $reconnect)
            {
                $this->reconnect = $reconnect;
                $this->dbh = new stdClass();
            }

            public function query(string $query): bool|int
            {
                if ($this->answers($query, $answer)) {
                    return $answer;
                }

                $moved = $this->reconnect === null ? null : ($this->reconnect)($query);
                if ($moved !== null) {
                    $this->session = $moved;
                }

                return parent::query($query);
            }

            public function get_var(?string $query = null, int $x = 0, int $y = 0): ?string
            {
                if ($query === 'SELECT CONNECTION_ID()') {
                    return (string) $this->session;
                }

                return parent::get_var($query, $x, $y);
            }

            /**
             * @return list<string> what was sent, the session checks left out
             */
            public function statements(): array
            {
                return array_values(array_filter($this->sent, static fn (string $sql): bool => $sql !== 'SELECT CONNECTION_ID()'));
            }
        };
    }
}
