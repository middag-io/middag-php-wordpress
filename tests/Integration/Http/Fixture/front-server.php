<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

// The router of `php -S` for the front entry over real HTTP: it serves the
// WordPress of WORDPRESS_DIR with FrontFixtureKernel booted on
// `plugins_loaded` and its routes added on `init`, with the production
// emitter, so a response carries the status line PHP really sends after
// `wp()` and `WP::handle_404()`. The site's address is the one the request
// names, so WordPress's canonical redirect keeps the port of the suite's
// server. The plugin's `handle()` runs on `template_redirect`, as a plugin
// hooks it. A request with `X-Front-It-Host-Error: 1`
// carries an authentication error code the adapter does not know. Every
// response carries `X-Front-It-Status-Before`, the status WordPress had sent
// when `template_redirect` began.

use Middag\WordPress\Http\Routing\PublicRouteRegistrar;
use Middag\WordPress\Tests\Integration\Http\Fixture\FrontFixtureKernel;

require dirname(__DIR__, 4) . '/vendor/autoload.php';

$wordpressDir = rtrim((string) getenv('WORDPRESS_DIR'), '/');

$address = static fn (): string => 'http://' . ($_SERVER['HTTP_HOST'] ?? 'localhost');

$GLOBALS['wp_filter'] = [
    'pre_option_home' => [10 => [['function' => $address, 'accepted_args' => 0]]],
    'pre_option_siteurl' => [10 => [['function' => $address, 'accepted_args' => 0]]],
    'plugins_loaded' => [10 => [['function' => static function (): void {
        FrontFixtureKernel::$realEmitter = true;
        FrontFixtureKernel::init();

        if (($_SERVER['HTTP_X_FRONT_IT_HOST_ERROR'] ?? '') === '1') {
            $GLOBALS['wp_rest_application_password_status'] = new WP_Error('acme_token_revoked', 'Revoked.');
        }

        // The status WordPress sent before the plugin runs, for the test to
        // prove the entry's own status line replaced it.
        add_action('template_redirect', static function (): void {
            header('X-Front-It-Status-Before: ' . http_response_code());
        }, 1);
        add_action('template_redirect', FrontFixtureKernel::handle(...));
        add_action('init', static function (): void {
            $public = FrontFixtureKernel::get(PublicRouteRegistrar::class);

            if ($public instanceof PublicRouteRegistrar) {
                FrontFixtureKernel::addRoutes($public);
                $public->register();
            }
        });
    }, 'accepted_args' => 0]]],
];

chdir($wordpressDir);

require $wordpressDir . '/index.php';
