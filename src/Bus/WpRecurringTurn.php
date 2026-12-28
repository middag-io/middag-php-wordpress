<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Bus;

use Closure;
use Middag\Framework\Bus\Contract\RecurringTurnInterface;
use Middag\Framework\Bus\Schedule\RecurringCommandDeclaration;
use Middag\WordPress\Database\WpNamedLock;
use Middag\WordPress\Support\GlobalsSupport;
use wpdb;

/**
 * The turn of each recurring command of one plugin: a named lock of the
 * database, which the server frees when the process dies (WP-010, rule 28).
 *
 * The tick of {@see WpRecurringScheduler} and a person who runs the command by
 * hand ({@see MessengerConsole}) ask this same turn. On a database with no named locks, such as SQLite, the work runs:
 * a missing guard does not stop a task.
 *
 * The lock belongs to the connection, so a run inside the run of the same
 * declaration, in the same request, has the turn too.
 *
 * @internal
 */
final readonly class WpRecurringTurn implements RecurringTurnInterface
{
    public function __construct(private string $component) {}

    public function run(RecurringCommandDeclaration $declaration, Closure $work): bool
    {
        $wpdb = GlobalsSupport::wpdb();
        $lock = $wpdb instanceof wpdb ? new WpNamedLock($wpdb, $this->lockName($declaration)) : null;
        $taken = $lock?->take();

        if ($taken === false) {
            return false;
        }

        try {
            $work();
        } finally {
            if ($taken === true) {
                $lock?->release();
            }
        }

        return true;
    }

    public function lockName(RecurringCommandDeclaration $declaration): string
    {
        return $this->component . WpRecurringScheduler::INFIX . WpRecurringProjection::fingerprint($declaration);
    }
}
