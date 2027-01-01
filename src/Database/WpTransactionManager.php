<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Database;

use LogicException;
use Middag\Framework\Database\Contract\TransactionManagerInterface;
use Middag\WordPress\Exception\WpOuterTransactionEndedException;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The framework's transaction boundaries over the `$wpdb` connection
 * adapter (WP-006, row 21).
 *
 * The atomic boundary is {@see WpdbConnectionAdapter::transaction()}: the
 * outermost call runs `START TRANSACTION` and `COMMIT`, a nested one a
 * savepoint, and a failure rolls its own work back and is rethrown. The
 * graceful boundary returns the failure instead, after the rollback, but
 * only at depth 0: inside an open transaction it rethrows, as the contract
 * says a nested boundary does, and nothing of the plugin is saved: a caller
 * that catches the failure and goes on receives it again at the end. An
 * exception that the caller throws by itself reaches who called it. A
 * failure of the outer boundary rolls back everything, the work of a nested
 * boundary that succeeded included.
 * The transaction belongs to the `$wpdb` connection, not to this manager:
 * a boundary another plugin opens inside this one is a savepoint.
 * When the server ends the transaction (a deadlock, DDL, a lock wait
 * timeout when `innodb_rollback_on_timeout` is ON, or a dropped session
 * wpdb replaced), the outer boundary throws instead of committing, and work
 * before and after that point may be committed
 * ({@see WpdbConnectionAdapter::transaction()}).
 *
 * Atomicity holds only for tables whose engine has transactions (InnoDB). A
 * write to a MyISAM table, as on old installs, is not undone by a rollback,
 * at depth 0 or to a savepoint: the server only warns (1196). The adapter
 * does not check the engine of the tables it writes; a plugin's own tables
 * take the server's default engine, InnoDB unless the site changed it.
 *
 * A graceful operation must not return a `Throwable`: its return would read
 * as a failure. It is refused with a `LogicException` whose previous is the
 * returned value, inside the boundary, so the work is rolled back and the
 * refusal is returned at depth 0 and rethrown when nested. The atomic
 * boundary returns whatever the operation returns.
 *
 * {@see afterCommit()} keeps its list on the connection too, so a boundary
 * of another plugin around this one runs the work after its own commit. Inside
 * a transaction that other code opened straight through `$wpdb` the work does
 * not run, and the log says so: its end is not seen. So do not clear a cache in
 * it: clear the cache of the framework directly, inside {@see executeAtomic()} or
 * {@see executeGraceful()}, and it is cleared after the commit, also there.
 *
 * @api
 */
final readonly class WpTransactionManager implements TransactionManagerInterface
{
    private const string NOT_RUN = 'A work that the plugin "{plugin}" registered for after the commit did not run: the end of its transaction could not be seen from here. A message to a queue in the same database is saved or undone with that transaction.';

    /**
     * @param string          $component the name of the plugin, for the log
     * @param LoggerInterface $logger    where a work of {@see afterCommit()} that failed or did not run is told
     */
    public function __construct(
        private WpdbConnectionAdapter $connection,
        private LoggerInterface $logger,
        private string $component = '',
    ) {}

    public function executeAtomic(callable $operation): mixed
    {
        return $this->connection->transaction(static fn (): mixed => $operation());
    }

    public function executeGraceful(callable $operation): mixed
    {
        $refusing = static function () use ($operation): mixed {
            $result = $operation();

            if ($result instanceof Throwable) {
                throw new LogicException('A graceful operation returned a Throwable, which would read as a failure: throw it or wrap it.', 0, $result);
            }

            return $result;
        };

        if ($this->connection->transactionDepth() > 0) {
            return $this->executeAtomic($refusing);
        }

        try {
            return $this->executeAtomic($refusing);
        } catch (WpOuterTransactionEndedException $wpOuterTransactionEndedException) {
            // Who opened that transaction must not go on as if it were open.
            throw $wpOuterTransactionEndedException;
        } catch (Throwable $throwable) {
            return $throwable;
        }
    }

    /**
     * Runs the work after the outermost commit, in the order of registration,
     * or now when no transaction is open. A rollback drops the work of the
     * part it undoes, a savepoint included. A work that fails is told in the
     * log, stops no other and undoes nothing.
     *
     * The work does not run, and the log says so, when the end of the
     * transaction cannot be seen: the server ended it, the commit failed, the
     * work is inside a transaction that other code opened, or another
     * copy of this package keeps the transactions in another format.
     *
     * @param callable(): void $work
     */
    public function afterCommit(callable $work): void
    {
        $logger = $this->logger;
        $plugin = ['plugin' => $this->component];

        $kept = $this->connection->afterCommit(static function (bool $committed) use ($work, $logger, $plugin): void {
            if (!$committed) {
                $logger->warning(self::NOT_RUN, $plugin);

                return;
            }

            try {
                $work();
            } catch (Throwable $throwable) {
                $logger->error('A work registered for after the commit failed; what was committed stays: {exception}', ['exception' => $throwable]);
            }
        });

        if (!$kept) {
            $logger->warning(self::NOT_RUN, $plugin);
        }
    }
}
