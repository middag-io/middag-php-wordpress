<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

if (!class_exists('ActionScheduler', false)) {
    /**
     * Action Scheduler with its store ready. Only for a test in its own process:
     * the rest of the suite runs as a site without it.
     */
    final class ActionScheduler
    {
        public static function is_initialized(): bool
        {
            return true;
        }
    }
}
