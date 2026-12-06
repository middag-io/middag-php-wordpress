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
 * The admin notice of a product that compiles its container in memory on
 * every request because it has no usable dump directory (WP-011, "Compiled
 * container and its dump").
 *
 * It prints only for a user who can activate plugins (`manage_network_plugins`
 * on a network), with fixed, escaped text that names the product and the
 * setting to give, and no file path.
 *
 * @internal
 */
final readonly class WpContainerCacheNotice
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
            '<div class="notice notice-warning"><p>%s</p></div>',
            esc_html(sprintf(
                'The plugin "%s" cannot write its compiled container and compiles it on every request. Set the plugin\'s container directory constant (WpProductOptions::$containerDirectory) to a writable directory outside the document root.',
                $this->componentName,
            )),
        );
    }

    private function network(): bool
    {
        return \function_exists('is_multisite') && is_multisite();
    }
}
