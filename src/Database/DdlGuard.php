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

use Middag\WordPress\Exception\WordPressDatabaseException;
use Middag\WordPress\Exception\WpTransactionOpenException;
use Middag\WordPress\Logging\LoggerWithoutContainer;
use Middag\WordPress\Runtime\WpKernel;
use wpdb;

/**
 * The one look before a statement that changes the tables, for every way of
 * the library that sends one past {@see WpdbConnectionAdapter::execute()}: the
 * server saves an open transaction before it, also the one of another plugin.
 * With `autocommit` off one is always open, so there it is sent, with a warning.
 *
 * @internal
 */
final readonly class DdlGuard
{
    /**
     * @param string $prefix      the table prefix of the plugin
     * @param string $what        what is about to run, as the start of a sentence
     * @param bool   $nothingDone whether it is the first step of the whole
     *
     * @throws WordPressDatabaseException when the server does not say whether one is open
     * @throws WpTransactionOpenException when a transaction is open, or nobody can tell that none is
     */
    public static function look(wpdb $wpdb, string $prefix, string $what, bool $nothingDone = false): void
    {
        // The state knows the ones of the library, and the server knows every one.
        if (!SeenTransactionState::on($wpdb)->mayBeOpen() && (!ServerTransaction::isOpen($wpdb) || ServerTransaction::waitsForACommit($wpdb))) {
            return;
        }

        if (!WpKernel::isUninstalling($prefix)) {
            throw new WpTransactionOpenException($what, $nothingDone);
        }

        // Its uninstall asked before the first step. From there a refusal would
        // leave the tables for good: WordPress deletes the plugin after it.
        LoggerWithoutContainer::create()->warning('{what} goes on in the uninstall with a transaction open, which the server saves before it.', ['what' => $what]);
    }
}
