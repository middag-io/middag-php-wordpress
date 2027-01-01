<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Exception;

use Middag\Framework\Database\Contract\TransactionManagerInterface;
use Middag\Framework\Exception\MiddagPersistenceException;
use Throwable;

/**
 * The work ran inside a transaction that other code opened straight through
 * `$wpdb`, and that transaction ended, or went back to an earlier savepoint,
 * before the work did: part of the work, and of what the other code wrote, may
 * be saved.
 *
 * It is always thrown, also by {@see TransactionManagerInterface::executeGraceful()}:
 * the code that opened the transaction must not go on as if it were open.
 *
 * @api
 */
final class WpOuterTransactionEndedException extends MiddagPersistenceException
{
    public function __construct(?Throwable $previous = null)
    {
        parent::__construct('The transaction that other code opened around this work ended or went back before it: part of the work may be saved.', 0, $previous);
    }
}
