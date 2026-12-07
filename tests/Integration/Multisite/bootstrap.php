<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

// Bootstrap of the multisite suite: a real WordPress network, on the tree of
// bin/wp-integration-setup.sh with WORDPRESS_MULTISITE=1 (prefix wpms_).

$wordpressDir = getenv('WORDPRESS_DIR');

if (!is_string($wordpressDir) || $wordpressDir === '' || !is_file($wordpressDir . '/wp-config.php')) {
    throw new RuntimeException('Set WORDPRESS_DIR to a WordPress tree prepared by bin/wp-integration-setup.sh.');
}

$wordpressDir = rtrim($wordpressDir, '/');

// The installer process inherits it, and wp-config.php reads it.
putenv('WORDPRESS_MULTISITE=1');

require_once dirname(__DIR__, 3) . '/vendor/autoload.php';

passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/install.php') . ' ' . escapeshellarg($wordpressDir), $exitCode);

if ($exitCode !== 0) {
    throw new RuntimeException(sprintf('WordPress network install failed with exit code %d.', $exitCode));
}

global $wpdb, $table_prefix, $current_site, $current_blog, $wp_rewrite, $shortcode_tags, $wp, $phpmailer, $wp_theme_directories;

$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['SERVER_NAME'] = 'localhost';
$_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/';

define('WP_USE_THEMES', false);

require_once $wordpressDir . '/wp-load.php';

if (!is_multisite()) {
    throw new RuntimeException('The multisite suite did not load a network.');
}
