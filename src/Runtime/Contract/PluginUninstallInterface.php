<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Runtime\Contract;

/**
 * The plugin's uninstall work that needs its services (WP-011, lifecycle).
 * `Kernel::uninstall()` runs the library's container-free cleanup and the
 * plugin's static `onUninstall()`, then boots and calls this entry when the
 * plugin registered one: a service of this id that the plugin lists in
 * `hostEntries()`. A failed boot or a throwing entry is logged and the
 * uninstall returns, so WordPress still deletes the plugin's files.
 *
 * @api
 */
interface PluginUninstallInterface
{
    public function uninstall(): void;
}
