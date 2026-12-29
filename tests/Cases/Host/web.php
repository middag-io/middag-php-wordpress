<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

// One request to a real site, in the web server of PHP: WordPress loads, the plugin
// of the set starts with the other plugins, and WordPress answers.
//
// CASE_SITE is the file that starts the plugin, and CASE_FOLDER its folder.

use Middag\WordPress\Tests\Cases\Host\HostedApplication;

require __DIR__ . '/autoload.php';

if (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https') {
    // What the settings of a site behind a server that ends the https have.
    $_SERVER['HTTPS'] = 'on';
}

$_SERVER['PHP_SELF'] = $_SERVER['SCRIPT_NAME'] = '/index.php';
putenv('CASES_CONFIG=' . __DIR__ . '/wp-config.php');
HostedApplication::$inSite = true;
$wp_filter['plugins_loaded'][1][] = ['function' => static function (): void {
    (require getenv('CASE_SITE'))((string) getenv('CASE_FOLDER'));
}, 'accepted_args' => 0];
define('WP_USE_THEMES', true);
$path = (string) parse_url((string) $_SERVER['REQUEST_URI'], PHP_URL_PATH);

if ($path === '/wp-admin/') {
    // The first page of the administration says it before WordPress loads.
    $_SERVER['PHP_SELF'] = $_SERVER['SCRIPT_NAME'] = '/wp-admin/index.php';
    define('WP_ADMIN', true);
}

require __DIR__ . '/load.php';

if ($path === '/wp-admin/') {
    require ABSPATH . 'wp-admin/index.php';

    return;
}

if ($path === '/wp-login.php') {
    $_SERVER['PHP_SELF'] = $_SERVER['SCRIPT_NAME'] = '/wp-login.php';

    require ABSPATH . 'wp-login.php';

    return;
}

wp();

require ABSPATH . WPINC . '/template-loader.php';
