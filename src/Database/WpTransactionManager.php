<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Database;

use LogicException;
use Middag\Framework\Database\Contract\TransactionManagerInterface;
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
 * says a nested boundary does, so the caller that holds the outer boundary
 * decides: the savepoint undid the nested work alone, and the outer
 * transaction is not doomed, so it may catch the failure and commit. A
 * failure of the outer boundary rolls back everything, the work of a nested
 * boundary that succeeded included.
 * The transaction belongs to the `$wpdb` connection, not to this manager:
 * a boundary another product opens inside this one is a savepoint.
 * When the server ends the transaction (a deadlock, DDL, a lock wait
 * timeout when `innodb_rollback_on_timeout` is ON, or a dropped session
 * wpdb replaced), the outer boundary throws instead of committing, and work
 * before and after that point may be committed
 * ({@see WpdbConnectionAdapter::transaction()}).
 *
 * Atomicity holds only for tables whose engine has transactions (InnoDB). A
 * write to a MyISAM table, as on old installs, is not undone by a rollback,
 * at depth 0 or to a savepoint: the server only warns (1196). The adapter
 * does not check the engine of the tables it writes; a product's own tables
 * take the server's default engine, InnoDB unless the site changed it.
 *
 * A graceful operation must not return a `Throwable`: its return would read
 * as a failure. It is refused with a `LogicException` whose previous is the
 * returned value, inside the boundary, so the work is rolled back and the
 * refusal is returned at depth 0 and rethrown when nested. The atomic
 * boundary returns whatever the operation returns.
 *
 * @experimental the framework port is experimental; its shape may change in a MINOR
 */
final readonly class WpTransactionManager implements TransactionManagerInterface
{
    public function __construct(
        private WpdbConnectionAdapter $connection,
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
        } catch (Throwable $throwable) {
            return $throwable;
        }
    }
}
