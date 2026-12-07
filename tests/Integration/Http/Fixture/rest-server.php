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
// `Authorization: Bearer <token>` as admin and tells the plugin so through
// RestFixtureKernel::$bearerUser; `<token>.unconfirmed` authenticates
// admin too, without telling the plugin, and `<token>.as-<login>`
// authenticates and confirms that user. A minimal SSO plugin, after the token
// plugin on `determine_current_user`, signs in the user its own cookie
// (`rest_fixture_sso=<login>`, not a WordPress login cookie) names, whatever
// user was picked before, as an SSO plugin that trusts its cookie does.
//
// Eight request headers shape the fixture for one request:
// `X-Rest-Fixture-Https: 1` serves it as HTTPS (`is_ssl()`, the secure login
// cookie); `X-Rest-Fixture-No-Bearer-Check: 1` boots the plugin without a
// bearer token check; `X-Rest-Fixture-No-App-Passwords: 1` turns application
// passwords off (`wp_is_application_passwords_available`);
// `X-Rest-Fixture-Ambient: 1` adds a plugin that signs in admin from any
// Basic header, as a plugin that maps the server's Basic authentication
// (`REMOTE_USER`, `PHP_AUTH_USER`) to a user does, which a browser repeats
// on every request to the site; `X-Rest-Fixture-Inner-Write: 1` makes the public
// `/ping` route run an internal `rest_do_request()` write to `/items`, with
// no nonce, and answer its status and error code; `X-Rest-Fixture-Serving: 1`
// sends the serving plugin as `X-Rest-Fixture-Serving` on the response and,
// on a route outside the plugin, runs a nested `rest_do_request()` read of
// `/ping` and answers its status and the serving plugin after it;
// `X-Rest-Fixture-Early-Dispatch: 1` runs a `rest_do_request()` of a route
// outside the plugin on `rest_api_init`, before WordPress dispatches the
// served request; `X-Rest-Fixture-Twin: 1` also activates a second REST
// plugin (RestTwinKernel) whose route nests a dispatch of this plugin's.

use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Tests\Integration\Http\Fixture\RestFixtureKernel;
use Middag\WordPress\Tests\Integration\Http\Fixture\RestTwinKernel;

require dirname(__DIR__, 4) . '/vendor/autoload.php';

$wordpressDir = rtrim((string) getenv('WORDPRESS_DIR'), '/');

$bearerToken = (string) getenv(RestFixtureKernel::BEARER_TOKEN_ENV);

if (($_SERVER['HTTP_X_REST_FIXTURE_HTTPS'] ?? '') === '1') {
    $_SERVER['HTTPS'] = 'on';
}

if (($_SERVER['HTTP_X_REST_FIXTURE_NO_BEARER_CHECK'] ?? '') === '1') {
    RestFixtureKernel::$withBearerCheck = false;
}

$ambient = ($_SERVER['HTTP_X_REST_FIXTURE_AMBIENT'] ?? '') === '1';

$noAppPasswords = ($_SERVER['HTTP_X_REST_FIXTURE_NO_APP_PASSWORDS'] ?? '') === '1';

$innerWrite = static function (mixed $result, WP_REST_Server $server, WP_REST_Request $request): mixed {
    if ($result !== null || ($_SERVER['HTTP_X_REST_FIXTURE_INNER_WRITE'] ?? '') !== '1' || $request->get_route() !== '/' . RestFixtureKernel::COMPONENT . '/v1/ping') {
        return $result;
    }

    $inner = new WP_REST_Request('POST', '/' . RestFixtureKernel::COMPONENT . '/v1/items');
    $inner->set_header('Content-Type', 'application/json');
    $inner->set_body('{"name":"inner"}');

    $response = rest_do_request($inner);
    $data = $response->get_data();

    return new WP_REST_Response(['inner_status' => $response->get_status(), 'inner_code' => is_array($data) ? ($data['code'] ?? null) : null]);
};

$serving = ($_SERVER['HTTP_X_REST_FIXTURE_SERVING'] ?? '') === '1';

$nestedRead = static function (WP_REST_Request $request): WP_REST_Response {
    $inner = rest_do_request(new WP_REST_Request('GET', '/' . RestFixtureKernel::COMPONENT . '/v1/ping'));

    return new WP_REST_Response(['inner_status' => $inner->get_status(), 'serving_after_inner' => WpKernel::servingComponent()]);
};

$GLOBALS['wp_filter'] = [
    'rest_api_init' => [10 => [['function' => static function () use ($serving, $nestedRead): void {
        if ($serving) {
            register_rest_route('serving-fixture/v1', '/nested', ['methods' => 'GET', 'callback' => $nestedRead, 'permission_callback' => '__return_true']);
        }
    }, 'accepted_args' => 0]], PHP_INT_MAX => [['function' => static function (): void {
        if (($_SERVER['HTTP_X_REST_FIXTURE_EARLY_DISPATCH'] ?? '') === '1') {
            rest_do_request(new WP_REST_Request('GET', '/serving-fixture/v1/early'));
        }
    }, 'accepted_args' => 0]]],
    'rest_post_dispatch' => [PHP_INT_MAX => [['function' => static function (mixed $response) use ($serving): mixed {
        if ($serving && $response instanceof WP_HTTP_Response) {
            $response->header('X-Rest-Fixture-Serving', WpKernel::servingComponent() ?? 'none');
        }

        return $response;
    }, 'accepted_args' => 1]]],
    'plugins_loaded' => [10 => [['function' => static function (): void {
        RestFixtureKernel::init();

        if (($_SERVER['HTTP_X_REST_FIXTURE_TWIN'] ?? '') === '1') {
            RestTwinKernel::init();
        }
    }, 'accepted_args' => 0]]],
    'wp_is_application_passwords_available' => [10 => [['function' => static fn (bool $available): bool => $available && !$noAppPasswords, 'accepted_args' => 1]]],
    'rest_pre_dispatch' => [5 => [['function' => $innerWrite, 'accepted_args' => 3]]],
    'determine_current_user' => [25 => [['function' => static function (mixed $userId) use ($ambient): mixed {
        if ($userId || !$ambient || !isset($_SERVER['PHP_AUTH_USER'])) {
            return $userId;
        }

        $admin = get_user_by('login', 'admin');

        return $admin instanceof WP_User ? $admin->ID : $userId;
    }, 'accepted_args' => 1]], 30 => [['function' => static function (mixed $userId) use ($bearerToken): mixed {
        $authorization = $_SERVER['HTTP_AUTHORIZATION'] ?? '';

        if ($userId || $bearerToken === '' || !is_string($authorization)) {
            return $userId;
        }

        $confirmed = hash_equals('Bearer ' . $bearerToken, $authorization);
        $login = 'admin';
        $asUser = 'Bearer ' . $bearerToken . RestFixtureKernel::AS_USER_SUFFIX;

        if (str_starts_with($authorization, $asUser)) {
            $confirmed = true;
            $login = substr($authorization, strlen($asUser));
        } elseif (!$confirmed && !hash_equals('Bearer ' . $bearerToken . RestFixtureKernel::UNCONFIRMED_SUFFIX, $authorization)) {
            return $userId;
        }

        $user = get_user_by('login', $login);

        if (!$user instanceof WP_User) {
            return $userId;
        }

        RestFixtureKernel::$bearerUser = $confirmed ? $user->ID : null;

        return $user->ID;
    }, 'accepted_args' => 1]], 40 => [['function' => static function (mixed $userId): mixed {
        $login = $_COOKIE[RestFixtureKernel::SSO_COOKIE] ?? null;
        $user = is_string($login) ? get_user_by('login', $login) : false;

        return $user instanceof WP_User ? $user->ID : $userId;
    }, 'accepted_args' => 1]]],
];

chdir($wordpressDir);

require $wordpressDir . '/index.php';
