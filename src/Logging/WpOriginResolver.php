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

use Middag\Framework\Kernel\Contract\HostComponentContextInterface;
use Middag\Framework\Logging\Contract\OriginResolverInterface;

/**
 * Where a log line comes from (WP-009, rule 9), the first match of: `cli`,
 * `task` (a task of the component runs), `rest`, `ajax`, `cron`, `admin`,
 * `web`.
 *
 * @api
 */
final readonly class WpOriginResolver implements OriginResolverInterface
{
    public function __construct(private HostComponentContextInterface $component) {}

    public function resolve(): string
    {
        return match (true) {
            \defined('WP_CLI') && \constant('WP_CLI') === true => 'cli',
            WpTaskAction::isRunning($this->component->componentName()) => 'task',
            \defined('REST_REQUEST') => 'rest',
            \function_exists('wp_doing_ajax') && wp_doing_ajax() => 'ajax',
            \function_exists('wp_doing_cron') && wp_doing_cron() => 'cron',
            \function_exists('is_admin') && is_admin() => 'admin',
            default => 'web',
        };
    }
}
