<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

// The configuration that the suite of WordPress reads. It installs a site of its
// own, with its own prefix, in the database of the integration suite.

define('ABSPATH', rtrim((string) getenv('WORDPRESS_DIR'), '/') . '/');
define('DB_NAME', (string) getenv('WORDPRESS_DB_NAME'));
define('DB_USER', (string) getenv('WORDPRESS_DB_USER'));
define('DB_PASSWORD', (string) getenv('WORDPRESS_DB_PASSWORD'));
define('DB_HOST', (string) getenv('WORDPRESS_DB_HOST'));
define('DB_CHARSET', 'utf8mb4');
define('DB_COLLATE', '');
define('WP_TESTS_DOMAIN', 'example.org');
define('WP_TESTS_EMAIL', 'admin@example.org');
define('WP_TESTS_TITLE', 'Test Blog');
define('WP_PHP_BINARY', PHP_BINARY);
define('WP_DEBUG', true);

$table_prefix = 'wputc_';
