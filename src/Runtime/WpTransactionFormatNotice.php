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

use Middag\WordPress\Database\SeenTransactionState;
use Middag\WordPress\Database\WpdbConnectionAdapter;
use Middag\WordPress\Database\WpTableNames;
use Middag\WordPress\Support\GlobalsSupport;
use Middag\WordPress\Support\HookSupport;
use wpdb;

/**
 * The admin notice of a plugin that opens no transaction, because a plugin with
 * another version of the library keeps them in another format.
 *
 * @internal
 */
final readonly class WpTransactionFormatNotice
{
    public function __construct(private string $componentName, private string $tablePrefix) {}

    public function register(): void
    {
        HookSupport::addAction($this->network() ? 'network_admin_notices' : 'admin_notices', $this->render(...));
    }

    public function render(): void
    {
        $wpdb = GlobalsSupport::wpdb();

        if (!$wpdb instanceof wpdb || !current_user_can($this->network() ? 'manage_network_plugins' : 'activate_plugins')) {
            return;
        }

        // The state is there only after a plugin builds its adapter, which reads
        // and writes nothing in the database. Each plugin builds one here, so of
        // two formats exactly one finds the other, also when nobody saved yet.
        new WpdbConnectionAdapter($wpdb, new WpTableNames($wpdb, $this->tablePrefix), null, $this->componentName);
        $seen = SeenTransactionState::on($wpdb);

        if ($seen->kept && $seen->version !== WpdbConnectionAdapter::STATE_VERSION) {
            printf('<div class="notice notice-error"><p>%s</p></div>', esc_html($seen->anotherFormat($this->componentName)));
        }
    }

    private function network(): bool
    {
        return \function_exists('is_multisite') && is_multisite();
    }
}
