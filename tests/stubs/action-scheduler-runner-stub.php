<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

// A stand-in for Action Scheduler's runner base class, for the unit suite:
// process_action() runs the callback the test passes, the way the real one
// runs the action's hook. The integration suite loads the real class.
if (!class_exists('ActionScheduler_Abstract_QueueRunner', false)) {
    abstract class ActionScheduler_Abstract_QueueRunner
    {
        public function process_action(Closure $action): void
        {
            $action();
        }
    }

    final class ActionScheduler_QueueRunner extends ActionScheduler_Abstract_QueueRunner {}
}
