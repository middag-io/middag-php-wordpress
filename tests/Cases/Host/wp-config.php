<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

// The settings of the WordPress of the cases. Every process of the tests has a
// database and a folder of uploads of its own, so two sets run together.

define('DB_NAME', getenv('CASES_DB_NAME'));
define('DB_USER', getenv('WORDPRESS_DB_USER'));
define('DB_PASSWORD', getenv('WORDPRESS_DB_PASSWORD'));
define('DB_HOST', getenv('WORDPRESS_DB_HOST'));
define('DB_CHARSET', 'utf8mb4');
define('DB_COLLATE', '');

foreach (['AUTH_KEY', 'SECURE_AUTH_KEY', 'LOGGED_IN_KEY', 'NONCE_KEY', 'AUTH_SALT', 'SECURE_AUTH_SALT', 'LOGGED_IN_SALT', 'NONCE_SALT'] as $name) {
    define($name, hash('sha256', DB_NAME . $name));
}

$table_prefix = 'wp_';

define('WP_DEBUG', getenv('CASES_DEBUG') === '1');
define('WP_DEBUG_DISPLAY', getenv('CASES_DISPLAY') === '1');
define('WP_DEBUG_LOG', false);
define('WP_LANG_DIR', __DIR__ . '/languages');
define('DISABLE_WP_CRON', true);
define('AUTOMATIC_UPDATER_DISABLED', true);

require_once ABSPATH . 'wp-settings.php';
