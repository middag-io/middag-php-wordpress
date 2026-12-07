<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Logging;

use Middag\WordPress\Support\HookSupport;

/**
 * Whether a task of the component runs: the current action is one of its
 * messenger or recurring hooks (WP-010).
 *
 * @internal
 */
final class WpTaskAction
{
    public static function isRunning(string $component): bool
    {
        $action = HookSupport::currentAction();

        return \is_string($action)
            && (str_starts_with($action, $component . '_messenger_') || str_starts_with($action, $component . '_recurring_'));
    }
}
