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

use Middag\WordPress\Exception\WpTransactionOpenException;

/**
 * Stops the deletion of a plugin before anything is removed, and says to who
 * asked for it to try again. WordPress keeps the files of the plugin, because
 * its own deletion ends with the request.
 *
 * @internal
 */
final readonly class WpUninstallRefusal
{
    public function __construct(private string $componentName, private string $pluginFile) {}

    /**
     * @throws WpTransactionOpenException when the answer to who asked did not end the request
     */
    public function stop(WpTransactionOpenException $refused): never
    {
        $message = sprintf('The plugin "%s" was not deleted: another plugin was saving at that moment. Nothing was removed. Try again.', $this->componentName);

        // The list of plugins shows this text in the row of the plugin.
        if (\function_exists('doing_action') && doing_action('wp_ajax_delete-plugin')) {
            wp_send_json_error([
                'delete' => 'plugin',
                'slug' => sanitize_key($this->componentName),
                'plugin' => plugin_basename($this->pluginFile),
                'errorMessage' => esc_html($message),
            ]);
        }

        // A page with a link back; WP-CLI shows it as the error of the command.
        if (\function_exists('wp_die')) {
            wp_die(esc_html($message), '', ['response' => 409, 'back_link' => true]);
        }

        throw $refused;
    }
}
