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
use Middag\Framework\Logging\Contract\ActorResolverInterface;
use Middag\WordPress\Support\UserSupport;

/**
 * Who acts, for a log line (WP-009, rule 8): `system` while a task of the
 * component runs, `user:<ID>` for a logged-in user, `system` under WP-Cron or
 * WP-CLI without a user, `anonymous` otherwise. Never a login name, an email
 * address or a display name.
 *
 * @api
 */
final readonly class WpActorResolver implements ActorResolverInterface
{
    public function __construct(private HostComponentContextInterface $component) {}

    public function resolve(): string
    {
        if (WpTaskAction::isRunning($this->component->componentName())) {
            return 'system';
        }

        $user = UserSupport::currentUserId();

        if ($user > 0) {
            return 'user:' . $user;
        }

        if ((\function_exists('wp_doing_cron') && wp_doing_cron()) || (\defined('WP_CLI') && \constant('WP_CLI') === true)) {
            return 'system';
        }

        return 'anonymous';
    }
}
