<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

// A request to admin-post.php run as its own process on the WordPress of
// WORDPRESS_DIR, for an anonymous caller with the method of argv[1]: the
// handler is gated by WpCallbackGate::enforce(), and the site's wp_die()
// handler returns instead of ending the request, as another plugin's
// handler may. Every line it prints is something that ran.

use Middag\WordPress\Http\WpSurface;
use Middag\WordPress\Security\WpCallbackGate;
use Middag\WordPress\Tests\Integration\Http\Fixture\FrontFixtureKernel;
use Middag\WordPress\Tests\Security\Fixture\CallbackActions;

require dirname(__DIR__, 4) . '/vendor/autoload.php';

$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['SERVER_NAME'] = 'localhost';
$_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';
$_SERVER['REQUEST_METHOD'] = (string) ($argv[1] ?? 'GET');
$_SERVER['REQUEST_URI'] = '/wp-admin/admin-post.php?action=callback_refusal';
$_GET = ['action' => 'callback_refusal'];

define('WP_USE_THEMES', false);

require rtrim((string) getenv('WORDPRESS_DIR'), '/') . '/wp-load.php';

FrontFixtureKernel::init();

add_filter('wp_die_handler', static fn (): Closure => static function (mixed $message, mixed $title = '', mixed $args = []): void {
    echo 'wp_die ', \is_array($args) ? (string) ($args['response'] ?? '') : '', "\n";
});

add_action('admin_post_nopriv_callback_refusal', static function (): void {
    $gate = FrontFixtureKernel::get(WpCallbackGate::class);
    assert($gate instanceof WpCallbackGate);
    $gate->enforce(CallbackActions::class, 'approve', WpSurface::Admin, ['POST']);

    echo "body ran\n";
});

do_action('admin_post_nopriv_callback_refusal');

echo "handler returned\n";
