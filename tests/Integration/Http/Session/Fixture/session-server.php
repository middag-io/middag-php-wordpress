<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

// The router of `php -S` for the session suite: it serves the WordPress of
// WORDPRESS_DIR with two products booted on `plugins_loaded`, their pages at
// `/session/<product>/...` (SessionPageEntry) and `wp-login.php` as it is, so
// the session cookies and headers are the ones PHP really sends.

use Middag\WordPress\Tests\Integration\Http\Session\Fixture\OtherSessionKernel;
use Middag\WordPress\Tests\Integration\Http\Session\Fixture\SessionFixtureKernel;
use Middag\WordPress\Tests\Integration\Http\Session\Fixture\SessionPageEntry;

require dirname(__DIR__, 5) . '/vendor/autoload.php';

$wordpressDir = rtrim((string) getenv('WORDPRESS_DIR'), '/');

$GLOBALS['wp_filter'] = [
    'plugins_loaded' => [10 => [['function' => static function (): void {
        SessionFixtureKernel::init();
        OtherSessionKernel::init();
    }, 'accepted_args' => 0]]],
    'wp_loaded' => [100 => [['function' => static function (): void {
        SessionPageEntry::run();
    }, 'accepted_args' => 0]]],
    // Application passwords over plain HTTP, for the stateless entry test.
    'wp_is_application_passwords_available' => [10 => [['function' => '__return_true', 'accepted_args' => 1]]],
];

chdir($wordpressDir);

$path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);

if ($path === '/wp-login.php') {
    require $wordpressDir . '/wp-login.php';

    return;
}

require $wordpressDir . '/index.php';
