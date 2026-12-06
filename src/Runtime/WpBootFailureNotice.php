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

use Middag\WordPress\Support\HookSupport;

/**
 * The admin notice of a product whose boot failed (WP-011, "Failure").
 *
 * It prints only for a user who can activate plugins (`manage_network_plugins`
 * on a network), with fixed, escaped text that names the product and says it
 * is inactive until the error log entry is resolved. It never shows the
 * exception message or a file path: those are in the error log only.
 *
 * @internal
 */
final readonly class WpBootFailureNotice
{
    public function __construct(
        private string $componentName,
    ) {}

    /**
     * Register {@see render()} on `admin_notices`, or on
     * `network_admin_notices` on a network.
     */
    public function register(): void
    {
        HookSupport::addAction($this->network() ? 'network_admin_notices' : 'admin_notices', $this->render(...));
    }

    public function render(): void
    {
        if (!current_user_can($this->network() ? 'manage_network_plugins' : 'activate_plugins')) {
            return;
        }

        printf(
            '<div class="notice notice-error"><p>%s</p></div>',
            esc_html(sprintf(
                'The plugin "%s" failed to start and is inactive until the error in the PHP error log is resolved.',
                $this->componentName,
            )),
        );
    }

    private function network(): bool
    {
        return \function_exists('is_multisite') && is_multisite();
    }
}
