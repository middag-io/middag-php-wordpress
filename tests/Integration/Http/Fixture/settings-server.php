<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

// The router of `php -S` for a Settings save over real HTTP: it serves the
// WordPress of WORDPRESS_DIR with RestFixtureKernel booted on
// `plugins_loaded`. On `admin_init` the plugin registers its settings group
// with the `items.edit` capability, first with fields named after options of
// WordPress (`default_role`, `users_can_register`) beside its own; when
// register() refuses them, it registers its own field alone, as a plugin
// would after the refusal.

use Middag\WordPress\Settings\Enum\FieldType;
use Middag\WordPress\Settings\Field;
use Middag\WordPress\Settings\Section;
use Middag\WordPress\Settings\SettingsPageRegistrar;
use Middag\WordPress\Settings\Tab;
use Middag\WordPress\Tests\Integration\Http\Fixture\RestFixtureKernel;

require dirname(__DIR__, 4) . '/vendor/autoload.php';

$wordpressDir = rtrim((string) getenv('WORDPRESS_DIR'), '/');

$GLOBALS['wp_filter'] = [
    'plugins_loaded' => [10 => [['function' => static function (): void {
        RestFixtureKernel::init();

        // The suite blocks external HTTP: no update check on admin_init.
        foreach (['_maybe_update_core', '_maybe_update_plugins', '_maybe_update_themes', 'wp_maybe_auto_update'] as $check) {
            remove_action('admin_init', $check);
        }
    }, 'accepted_args' => 0]]],
    'admin_init' => [10 => [['function' => static function (): void {
        $pages = RestFixtureKernel::get(SettingsPageRegistrar::class);
        assert($pages instanceof SettingsPageRegistrar);
        $tabs = static fn (array $fields): array => [new Tab('general', 'General', [new Section('rest_fixture_core', 'Core', $fields)])];

        try {
            $pages->register('rest-fixture-settings', 'rest_fixture_settings', $tabs([
                new Field('rest_fixture_name', 'Name'),
                new Field('default_role', 'Role'),
                new Field('users_can_register', 'Registration'),
            ]), 'items.edit');
        } catch (LogicException) {
            $pages->register('rest-fixture-settings', 'rest_fixture_settings', $tabs([new Field('rest_fixture_name', 'Name'), new Field('rest_fixture_secret', 'Secret', FieldType::Password)]), 'items.edit');
        }
    }, 'accepted_args' => 0]]],
];

// Serve the script the request names (`/wp-admin/options.php`), as a web
// server would.
$path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
$script = str_ends_with($path, '.php') && !str_contains($path, '..') && is_file($wordpressDir . $path) ? $path : '/index.php';
$_SERVER['SCRIPT_NAME'] = $_SERVER['PHP_SELF'] = $script;
$_SERVER['SCRIPT_FILENAME'] = $wordpressDir . $script;

chdir(dirname($wordpressDir . $script));

require $wordpressDir . $script;
