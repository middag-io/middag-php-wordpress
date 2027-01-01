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

use Middag\Framework\Exception\MiddagPersistenceException;

/**
 * A change of the tables was refused because a transaction is open on the
 * connection, of this plugin or of another one: the server saves the open
 * transaction before such a statement, and it could not be undone any more.
 *
 * @api
 */
final class WpTransactionOpenException extends MiddagPersistenceException
{
    /**
     * @param string $what        what was refused, as the start of the sentence
     * @param bool   $nothingDone whether it was refused before its first step
     */
    public function __construct(string $what, public readonly bool $nothingDone = false)
    {
        parent::__construct($what . ' was refused: a transaction is open on the connection, of this plugin or of another one, and a change of the tables would save it before its end. Do it after that transaction ends.');
    }
}
