<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

// The router of `php -S` for TwoPluginsOneSiteTest: the WordPress of
// WORDPRESS_DIR with two fixture plugins active at once, the front plugin
// (FrontFixtureKernel, a public page) and the REST plugin (RestFixtureKernel,
// REST routes). Each REST response names the serving plugin in
// `X-Two-Plugins-Serving`.

use Middag\WordPress\Http\Routing\PublicRouteRegistrar;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Tests\Integration\Http\Fixture\FrontFixtureKernel;
use Middag\WordPress\Tests\Integration\Http\Fixture\RestFixtureKernel;

require dirname(__DIR__, 4) . '/vendor/autoload.php';

$wordpressDir = rtrim((string) getenv('WORDPRESS_DIR'), '/');

$address = static fn (): string => 'http://' . ($_SERVER['HTTP_HOST'] ?? 'localhost');

$GLOBALS['wp_filter'] = [
    'pre_option_home' => [10 => [['function' => $address, 'accepted_args' => 0]]],
    'pre_option_siteurl' => [10 => [['function' => $address, 'accepted_args' => 0]]],
    'plugins_loaded' => [10 => [['function' => static function (): void {
        FrontFixtureKernel::$realEmitter = true;
        FrontFixtureKernel::init();
        RestFixtureKernel::init();

        add_action('template_redirect', FrontFixtureKernel::handle(...));
        add_action('init', static function (): void {
            $public = FrontFixtureKernel::get(PublicRouteRegistrar::class);

            if ($public instanceof PublicRouteRegistrar) {
                FrontFixtureKernel::addRoutes($public);
                $public->register();
            }
        });
        add_filter('rest_post_dispatch', static function (mixed $response): mixed {
            if ($response instanceof WP_HTTP_Response) {
                $response->header('X-Two-Plugins-Serving', WpKernel::servingComponent() ?? 'none');
            }

            return $response;
        }, PHP_INT_MAX);
    }, 'accepted_args' => 0]]],
];

chdir($wordpressDir);

require $wordpressDir . '/index.php';
