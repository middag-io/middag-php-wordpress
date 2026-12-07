<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

// Installs a fresh WordPress network for the multisite suite, in its own PHP
// process (see ../install.php). The first site is installed before MULTISITE
// exists, then the network tables and the network are created, as WordPress's
// own network setup does. Every table with the prefix wpms_ is dropped first.

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$wordpressDir = $argv[1] ?? '';

if ($wordpressDir === '' || !is_file($wordpressDir . '/wp-config.php') || getenv('WORDPRESS_MULTISITE') !== '1') {
    fwrite(STDERR, "install.php: pass the WordPress directory prepared by bin/wp-integration-setup.sh, with WORDPRESS_MULTISITE=1.\n");

    exit(1);
}

$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['SERVER_NAME'] = 'localhost';
$_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/';

define('MIDDAG_INSTALLING_FIRST_SITE', true);
define('WP_INSTALLING', true);
define('WP_USE_THEMES', false);

require_once $wordpressDir . '/wp-load.php';

require_once ABSPATH . 'wp-admin/includes/upgrade.php';

$tables = $wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($wpdb->prefix) . '%'));

foreach ($tables as $table) {
    $wpdb->query('DROP TABLE IF EXISTS `' . str_replace('`', '', (string) $table) . '`');
}

wp_cache_flush();

$result = wp_install('Integration', 'admin', 'admin@example.org', false, '', 'password');

if (!isset($result['user_id']) || (int) $result['user_id'] <= 0) {
    fwrite(STDERR, "install.php: wp_install() did not create the administrator.\n");

    exit(1);
}

// A single-site load leaves $wpdb without the network tables' names, which
// install_network() and populate_network() write to.
foreach ($wpdb->ms_global_tables as $table) {
    $wpdb->{$table} = $wpdb->base_prefix . $table;
}

install_network();
$network = populate_network(1, 'localhost', 'admin@example.org', 'Integration network', '/', false);

if ($network !== true) {
    fwrite(STDERR, "install.php: populate_network() failed.\n");

    exit(1);
}

fwrite(STDOUT, sprintf("Installed a WordPress %s network in %s\n", $GLOBALS['wp_version'], DB_NAME));
