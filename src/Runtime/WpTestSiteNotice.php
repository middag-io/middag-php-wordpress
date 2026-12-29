<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Runtime;

use Middag\WordPress\Mail\WpSafeDestinationTransport;
use Middag\WordPress\Support\HookSupport;

/**
 * The admin notice of a site that WordPress says is not production: the e-mails
 * of the plugin do not reach its customers ({@see WpSafeDestinationTransport}).
 * A copy of a site that became the real one, and kept the mark, is seen here.
 *
 * It prints only for a user who can activate plugins (`manage_network_plugins`
 * on a network), with fixed, escaped text.
 *
 * @internal
 */
final readonly class WpTestSiteNotice
{
    public function __construct(private string $componentName, private ?string $environment) {}

    /**
     * Register {@see render()} on `admin_notices`, or on
     * `network_admin_notices` on a network; in production, nothing.
     */
    public function register(): void
    {
        if ($this->environment === null || $this->environment === 'production') {
            return;
        }

        HookSupport::addAction($this->network() ? 'network_admin_notices' : 'admin_notices', $this->render(...));
    }

    public function render(): void
    {
        if (!current_user_can($this->network() ? 'manage_network_plugins' : 'activate_plugins')) {
            return;
        }

        printf(
            '<div class="notice notice-warning"><p>%s</p></div>',
            esc_html(sprintf(
                'This site is marked as "%s" (WP_ENVIRONMENT_TYPE), so the e-mails of the plugin "%s" do not reach its customers. They go to the address in the setting %s, or nowhere when it is empty.',
                $this->environment,
                $this->componentName,
                WpSafeDestinationTransport::SETTING,
            )),
        );
    }

    private function network(): bool
    {
        return \function_exists('is_multisite') && is_multisite();
    }
}
