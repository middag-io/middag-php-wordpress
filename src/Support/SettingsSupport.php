<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Support;

use Middag\WordPress\Settings\SettingsRegistrar;

/**
 * Thin wrapper over WordPress's Settings API functions.
 *
 * Isolates `register_setting`, `add_settings_section`, and `add_settings_field`
 * behind a small seam so the {@see SettingsRegistrar}
 * never touches the platform functions directly. Each method degrades to a safe
 * no-op when the Settings API is unavailable (WP-CLI / cron / boot before
 * `wp-admin/includes/template.php` loads), which keeps the registrar callable in
 * every context.
 *
 * @internal
 */
final class SettingsSupport
{
    /**
     * Register a setting and its sanitize/default metadata under an option group.
     *
     * @param array<string, mixed> $args register_setting() args (e.g.
     *                                   `sanitize_callback`, `default`, `type`,
     *                                   `show_in_rest`)
     */
    public static function registerSetting(string $optionGroup, string $optionName, array $args = []): void
    {
        if (!function_exists('register_setting')) {
            // @codeCoverageIgnoreStart
            return;
            // @codeCoverageIgnoreEnd
        }

        register_setting($optionGroup, $optionName, $args);
    }

    /**
     * The option group a setting is registered under, or null when no group
     * registered it (`get_registered_settings()`, `$wp_registered_settings`).
     */
    public static function registeredGroup(string $optionName): ?string
    {
        // get_registered_settings() returns this global (wp-includes/option.php).
        $settings = $GLOBALS['wp_registered_settings'] ?? null;
        $setting = \is_array($settings) ? ($settings[$optionName] ?? null) : null;
        $group = \is_array($setting) ? ($setting['group'] ?? null) : null;

        return \is_string($group) ? $group : null;
    }

    /**
     * Add a settings section to an admin page.
     *
     * @param callable             $callback renders the section's intro markup
     * @param array<string, mixed> $args     add_settings_section() args
     */
    public static function addSection(string $id, string $title, callable $callback, string $page, array $args = []): void
    {
        if (!function_exists('add_settings_section')) {
            // @codeCoverageIgnoreStart
            return;
            // @codeCoverageIgnoreEnd
        }

        add_settings_section($id, $title, $callback, $page, $args);
    }

    /**
     * Add a settings field to a section on an admin page.
     *
     * @param callable             $callback renders the field's control markup
     * @param array<string, mixed> $args     add_settings_field() args
     */
    public static function addField(string $id, string $title, callable $callback, string $page, string $section = 'default', array $args = []): void
    {
        if (!function_exists('add_settings_field')) {
            // @codeCoverageIgnoreStart
            return;
            // @codeCoverageIgnoreEnd
        }

        add_settings_field($id, $title, $callback, $page, $section, $args);
    }
}
