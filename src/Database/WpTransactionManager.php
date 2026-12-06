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
 *
 * Atomicity holds only for tables whose engine has transactions (InnoDB). A
 * write to a MyISAM table, as on old installs, is not undone by a rollback,
 * at depth 0 or to a savepoint: the server only warns (1196). The adapter
 * does not check the engine of the tables it writes; a product's own tables
 * take the server's default engine, InnoDB unless the site changed it.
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
        if ($this->connection->transactionDepth() > 0) {
            return $this->executeAtomic($operation);
        }

        try {
            return $this->executeAtomic($operation);
        } catch (Throwable $throwable) {
            return $throwable;
        }
    }
}
