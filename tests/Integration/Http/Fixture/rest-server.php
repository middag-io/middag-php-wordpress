<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

// The router of `php -S` for the suite's tests over real HTTP: it serves the
// WordPress of WORDPRESS_DIR with RestFixtureKernel booted on
// `plugins_loaded`, so a response goes through `serve_request()` and the
// headers PHP really sends. With MIDDAG_REST_FIXTURE_BEARER_TOKEN set, a
// minimal token plugin on `determine_current_user` authenticates
// `Authorization: Bearer <token>` as admin and tells the product so through
// RestFixtureKernel::$bearerConfirmed; `<token>.unconfirmed` authenticates
// admin too, without telling the product.

use Middag\WordPress\Tests\Integration\Http\Fixture\RestFixtureKernel;

require dirname(__DIR__, 4) . '/vendor/autoload.php';

$wordpressDir = rtrim((string) getenv('WORDPRESS_DIR'), '/');

$bearerToken = (string) getenv(RestFixtureKernel::BEARER_TOKEN_ENV);

$GLOBALS['wp_filter'] = [
    'plugins_loaded' => [10 => [['function' => static function (): void {
        RestFixtureKernel::init();
    }, 'accepted_args' => 0]]],
    'determine_current_user' => [30 => [['function' => static function (mixed $userId) use ($bearerToken): mixed {
        $authorization = $_SERVER['HTTP_AUTHORIZATION'] ?? '';

        if ($userId || $bearerToken === '' || !is_string($authorization)) {
            return $userId;
        }

        $confirmed = hash_equals('Bearer ' . $bearerToken, $authorization);

        if (!$confirmed && !hash_equals('Bearer ' . $bearerToken . RestFixtureKernel::UNCONFIRMED_SUFFIX, $authorization)) {
            return $userId;
        }

        $admin = get_user_by('login', 'admin');

        if (!$admin instanceof WP_User) {
            return $userId;
        }

        RestFixtureKernel::$bearerConfirmed = $confirmed;

        return $admin->ID;
    }, 'accepted_args' => 1]]],
];

chdir($wordpressDir);

require $wordpressDir . '/index.php';
