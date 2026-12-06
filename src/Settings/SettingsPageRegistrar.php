<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Settings;

use LogicException;
use Middag\WordPress\Http\Contract\ResponseEmitterInterface;
use Middag\WordPress\Http\PhpSapiEmitter;
use Middag\WordPress\Http\WpSurface;
use Middag\WordPress\Security\WpCallbackGate;
use Middag\WordPress\Security\WpCapabilityMap;
use Middag\WordPress\Support\AdminSupport;
use Middag\WordPress\Support\EscapeSupport;
use Middag\WordPress\Support\HookSupport;
use Middag\WordPress\Support\SettingsSupport;

/**
 * Declarative settings pages: describe tabs → sections → {@see Field}s once
 * and this registrar wires everything through the WordPress Settings API —
 * `register_setting()` (with the field's type-default sanitizer),
 * `add_settings_section()` and `add_settings_field()` (rendered by
 * {@see FieldRenderer}).
 *
 * Each tab registers under `{page}-{tabSlug}`; the product's render renders
 * the active tab with `settings_fields($optionGroup)` +
 * `do_settings_sections("{page}-{tabSlug}")`. Replaces the hand-rolled
 * settings frameworks every plugin reinvents.
 *
 * Access (WP-008, rule 23, "Settings screens"): {@see register()} takes a
 * domain capability key of the product's {@see WpCapabilityMap}, with no
 * default; an unmapped key is a `LogicException`, and so is one of
 * WordPress's own option groups ({@see self::WORDPRESS_OPTION_GROUPS}), whose
 * save must stay at `manage_options`. The mapped capability is
 * the one every setting's save rechecks, and the registrar filters
 * `option_page_capability_<optionGroup>` to it, so WordPress's own
 * `options.php` checks the product's capability instead of
 * `manage_options`. {@see addPage()} adds the page to the menu with the
 * mapped capability of its key, and its page callback asks
 * {@see WpCallbackGate::enforce()} for the page's named domain action, with
 * `['GET', 'HEAD']` and `nonceOnSafeMethod: false`, before the render runs.
 *
 * Use one option group per tab (call `register()` once per tab, each with its
 * own `$optionGroup`). WordPress `options.php` saves every option of the posted
 * group and writes null to the ones missing from the form, so a group shared by
 * several tabs makes saving one tab erase the fields of the others.
 *
 * The library registers it in the product's container; read it by id
 * (`Kernel::get(SettingsPageRegistrar::class)`). The staging
 * {@see SettingsRegistrar} (an implementation detail) defaults to a fresh
 * instance, so consumers never name it.
 *
 * @api
 */
final readonly class SettingsPageRegistrar
{
    /**
     * The option groups of WordPress's own settings screens
     * (`wp-admin/options.php`), which {@see register()} refuses: `options.php`
     * checks only `option_page_capability_<group>` before it saves a group, so
     * lowering one of these would let the product's capability write core
     * options (`users_can_register` and `default_role` in `general`, any option
     * listed in `page_options` in `options`).
     *
     * @var list<non-empty-string>
     */
    public const array WORDPRESS_OPTION_GROUPS = ['general', 'discussion', 'media', 'reading', 'writing', 'misc', 'options', 'privacy', 'permalink'];

    /**
     * The options WordPress's own settings screens save (`$allowed_options`
     * of `wp-admin/options.php`), which {@see register()} refuses as a field
     * name: `options.php` saves every option a group lists with the group's
     * capability, so a field named `default_role` or `users_can_register` in
     * a group of the product would let the product's capability write it.
     *
     * @var list<non-empty-string>
     */
    public const array WORDPRESS_OPTIONS = [
        'WPLANG',
        'avatar_default',
        'avatar_rating',
        'blog_charset',
        'blog_public',
        'blogdescription',
        'blogname',
        'close_comments_days_old',
        'close_comments_for_old_posts',
        'comment_max_links',
        'comment_moderation',
        'comment_order',
        'comment_previously_approved',
        'comment_registration',
        'comments_notify',
        'comments_per_page',
        'date_format',
        'default_category',
        'default_comment_status',
        'default_comments_page',
        'default_email_category',
        'default_link_category',
        'default_ping_status',
        'default_pingback_flag',
        'default_post_format',
        'default_role',
        'disallowed_keys',
        'gmt_offset',
        'home',
        'image_default_align',
        'image_default_link_type',
        'image_default_size',
        'large_size_h',
        'large_size_w',
        'mailserver_login',
        'mailserver_pass',
        'mailserver_port',
        'mailserver_url',
        'medium_size_h',
        'medium_size_w',
        'moderation_keys',
        'moderation_notify',
        'new_admin_email',
        'page_comments',
        'page_for_posts',
        'page_on_front',
        'ping_sites',
        'posts_per_page',
        'posts_per_rss',
        'require_name_email',
        'rss_use_excerpt',
        'show_avatars',
        'show_comments_cookies_opt_in',
        'show_on_front',
        'site_icon',
        'siteurl',
        'start_of_week',
        'thread_comments',
        'thread_comments_depth',
        'thumbnail_crop',
        'thumbnail_size_h',
        'thumbnail_size_w',
        'time_format',
        'timezone_string',
        'upload_path',
        'upload_url_path',
        'uploads_use_yearmonth_folders',
        'use_balanceTags',
        'use_smilies',
        'users_can_register',
        'wp_notes_notify',
    ];

    /**
     * Options of WordPress that no settings screen lists and that decide who
     * may do what or what code runs, also refused as a field name. The role
     * table, `<table prefix>user_roles`, is refused as any name that ends
     * with `user_roles`.
     *
     * @var list<non-empty-string>
     */
    public const array WORDPRESS_PROTECTED_OPTIONS = [
        'active_plugins',
        'active_sitewide_plugins',
        'admin_email',
        'auto_update_plugins',
        'auto_update_themes',
        'category_base',
        'cron',
        'permalink_structure',
        'recently_activated',
        'rewrite_rules',
        'stylesheet',
        'tag_base',
        'template',
        'uninstall_plugins',
        'wp_page_for_privacy_policy',
    ];

    public function __construct(
        private WpCapabilityMap $capabilities,
        private WpCallbackGate $gate,
        private SettingsRegistrar $settings = new SettingsRegistrar(),
        private FieldRenderer $renderer = new FieldRenderer(),
        private ResponseEmitterInterface $emitter = new PhpSapiEmitter(),
    ) {}

    /**
     * Stage and register every tab of a settings page.
     *
     * @param non-empty-string $page          settings page slug ({@see addPage()} adds it to the menu)
     * @param non-empty-string $optionGroup   register_setting() option group; use a distinct group for each tab (see the class docblock)
     * @param list<Tab>        $tabs
     * @param string           $capabilityKey the domain capability key that may write the options, mapped through the product's capability map
     *
     * @throws LogicException for a key the capability map does not hold, for one of WordPress's own option groups ({@see self::WORDPRESS_OPTION_GROUPS}), or for a field named after an option of WordPress ({@see self::WORDPRESS_OPTIONS}, {@see self::WORDPRESS_PROTECTED_OPTIONS}) or of another group
     */
    public function register(string $page, string $optionGroup, array $tabs, string $capabilityKey): void
    {
        $capability = $this->capability($capabilityKey, $page);

        if (\in_array($optionGroup, self::WORDPRESS_OPTION_GROUPS, true)) {
            throw new LogicException(sprintf(
                'The settings page "%s" names the option group "%s", which is one of WordPress\'s own settings screens; its save capability stays manage_options, so use a group of the product.',
                $page,
                $optionGroup,
            ));
        }

        // Every field is checked before anything is staged: a refused name
        // registers nothing of the page.
        foreach ($tabs as $tab) {
            foreach ($tab->sections as $section) {
                foreach ($section->fields as $field) {
                    $this->assertOwnOption($page, $optionGroup, $field->name);
                }
            }
        }

        foreach ($tabs as $tab) {
            $tabPage = $this->tabPage($page, $tab);

            foreach ($tab->sections as $section) {
                $emitter = $this->emitter;
                SettingsSupport::addSection(
                    $section->id,
                    $section->title,
                    static function () use ($section, $emitter): void {
                        if ($section->description !== '') {
                            $emitter->write('<p>' . EscapeSupport::html($section->description) . '</p>');
                        }
                    },
                    $tabPage,
                );

                foreach ($section->fields as $field) {
                    $this->settings->add(new SettingDefinition(
                        optionGroup: $optionGroup,
                        optionName: $field->name,
                        default: $field->default,
                        capability: $capability,
                        sanitizer: $field->resolveSanitizer(),
                        page: $tabPage,
                        section: $section->id,
                        title: $field->title,
                        render: fn (): string => $this->echoField($field),
                    ));
                }
            }
        }

        $this->settings->register();

        // options.php checks this capability before it saves the group
        // (wp-admin/options.php), instead of manage_options.
        HookSupport::addFilter('option_page_capability_' . $optionGroup, static fn (): string => $capability);
    }

    /**
     * Add the settings page under a parent menu with the mapped capability of
     * its key. The page callback asks the gate for the page's named domain
     * action, the method that carries `#[Auth(capabilities: [...])]`, with
     * `['GET', 'HEAD']` and `nonceOnSafeMethod: false` (the page only
     * renders; the save posts to `options.php`), and runs the render only on
     * a grant: a refusal ends the request with `wp_die()` 401, 403 or 405.
     *
     * @param non-empty-string $parentSlug    the parent menu slug (`options-general.php` for the Settings menu)
     * @param non-empty-string $page          the page slug, the one given to {@see register()}
     * @param string           $capabilityKey the domain capability key that may open the page
     * @param object|string    $controller    the class (or object) of the page's named domain action
     * @param string           $action        the method that carries the action's `#[Auth]`
     * @param callable(): void $render        renders the page body
     *
     * @return false|string the page's hook suffix, or false when WordPress refused the page
     *
     * @throws LogicException for a key the capability map does not hold
     */
    public function addPage(string $parentSlug, string $page, string $pageTitle, string $menuTitle, string $capabilityKey, object|string $controller, string $action, callable $render): false|string
    {
        $capability = $this->capability($capabilityKey, $page);

        return AdminSupport::addSubmenuPage($parentSlug, $pageTitle, $menuTitle, $capability, $page, function () use ($controller, $action, $render): void {
            $this->gate->enforce($controller, $action, WpSurface::Admin, ['GET', 'HEAD'], nonceOnSafeMethod: false);
            $render();
        });
    }

    /**
     * The settings-page slug a tab's sections register under.
     */
    public function tabPage(string $page, Tab $tab): string
    {
        return $page . '-' . $tab->slug;
    }

    /**
     * Refuse a field that would save an option of WordPress, or an option
     * another group registered, with the product's capability.
     *
     * @throws LogicException for an option of WordPress or of another group
     */
    private function assertOwnOption(string $page, string $optionGroup, string $optionName): void
    {
        // The role table is `<table prefix>user_roles`, whatever the prefix.
        if (\in_array($optionName, self::WORDPRESS_OPTIONS, true) || \in_array($optionName, self::WORDPRESS_PROTECTED_OPTIONS, true) || str_ends_with($optionName, 'user_roles')) {
            throw new LogicException(sprintf(
                'The settings page "%s" has a field "%s", which is an option of WordPress; options.php would save it with the product\'s capability, so name the product\'s own option.',
                $page,
                $optionName,
            ));
        }

        $registered = SettingsSupport::registeredGroup($optionName);

        if ($registered !== null && $registered !== $optionGroup) {
            throw new LogicException(sprintf(
                'The settings page "%s" has a field "%s", which the option group "%s" already registers; options.php would save it with the capability of "%s".',
                $page,
                $optionName,
                $registered,
                $optionGroup,
            ));
        }
    }

    /**
     * The mapped capability of a domain key; an unmapped key fails the
     * registration (WP-008, rule 10).
     */
    private function capability(string $capabilityKey, string $page): string
    {
        return $this->capabilities->capabilityFor($capabilityKey) ?? throw new LogicException(sprintf(
            'The settings page "%s" names the capability key "%s", which the capability map does not hold; map it, there is no default capability.',
            $page,
            $capabilityKey,
        ));
    }

    private function echoField(Field $field): string
    {
        $html = $this->renderer->render($field);
        $this->emitter->write($html);

        return $html;
    }
}
