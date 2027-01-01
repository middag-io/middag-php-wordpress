<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

// The configuration that the suite of WordPress reads. It installs a site of its
// own, with its own prefix, in the database of the integration suite.

// By a list, so the tools that read tests/ do not take these for the values of the library.
foreach ([
    'ABSPATH' => rtrim((string) getenv('WORDPRESS_DIR'), '/') . '/',
    'DB_NAME' => (string) getenv('WORDPRESS_DB_NAME'),
    'DB_USER' => (string) getenv('WORDPRESS_DB_USER'),
    'DB_PASSWORD' => (string) getenv('WORDPRESS_DB_PASSWORD'),
    'DB_HOST' => (string) getenv('WORDPRESS_DB_HOST'),
    'DB_CHARSET' => 'utf8mb4',
    'DB_COLLATE' => '',
    'WP_TESTS_DOMAIN' => 'example.org',
    'WP_TESTS_EMAIL' => 'admin@example.org',
    'WP_TESTS_TITLE' => 'Test Blog',
    'WP_PHP_BINARY' => PHP_BINARY,
    'WP_DEBUG' => true,
] as $name => $value) {
    define($name, $value);
}

$table_prefix = 'wputc_';
