<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Http;

use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Tests\Integration\Http\Fixture\RecordingLogger;
use Middag\WordPress\Tests\Integration\Http\Fixture\Rest\ItemsController;
use Middag\WordPress\Tests\Integration\Http\Fixture\RestFixtureKernel;
use PHPUnit\Framework\TestCase;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use WP_User;

/**
 * Boots {@see RestFixtureKernel} on the real WordPress of the suite, once per
 * class, with four callers: nobody, a subscriber without the plugin's
 * capabilities, a viewer and an editor. A request is dispatched by the real
 * REST server and passed through `rest_post_dispatch`, as `serve_request()`
 * does before it sends the response.
 *
 * @internal
 */
abstract class RestFixtureTestCase extends TestCase
{
    public const string NS = '/' . RestFixtureKernel::COMPONENT . '/v1';

    /** @var array{subscriber: int, viewer: int, editor: int} */
    protected static array $users = ['subscriber' => 0, 'viewer' => 0, 'editor' => 0];

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        WpKernel::resetAll();

        foreach (['subscriber' => [], 'viewer' => ['items.view'], 'editor' => ['items.view', 'items.edit']] as $name => $keys) {
            $id = wp_insert_user([
                'user_login' => 'rest_fixture_' . $name,
                'user_pass' => wp_generate_password(),
                'user_email' => $name . '@rest-fixture.example.org',
                'role' => 'subscriber',
            ]);
            self::assertIsInt($id);
            self::$users[$name] = $id;
            $user = get_user_by('id', $id);
            self::assertInstanceOf(WP_User::class, $user);

            foreach ($keys as $key) {
                $user->add_cap(RestFixtureKernel::CAPABILITIES[$key]);
            }
        }

        RestFixtureKernel::init();
        self::assertNotNull(RestFixtureKernel::container());

        $GLOBALS['wp_rest_server'] = null;
        self::assertInstanceOf(WP_REST_Server::class, rest_get_server());
    }

    public static function tearDownAfterClass(): void
    {
        require_once ABSPATH . 'wp-admin/includes/user.php';

        foreach (self::$users as $id) {
            wp_delete_user($id);
        }

        WpKernel::resetAll();
        $GLOBALS['wp_rest_server'] = null;
        remove_all_actions('rest_api_init');
        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        ItemsController::$ran = [];
        ItemsController::$received = null;
        // Another test that validated a login cookie in this process leaves
        // WordPress's cookie flag set, and rest_cookie_check_errors() would
        // then demote the user of a request with no nonce.
        unset($GLOBALS['wp_rest_auth_cookie']);
        wp_set_current_user(0);
    }

    protected function tearDown(): void
    {
        wp_set_current_user(0);
        unset($GLOBALS['wp_rest_application_password_status'], $GLOBALS['wp_rest_auth_cookie']);
    }

    protected function as(string $user): void
    {
        wp_set_current_user($user === 'nobody' ? 0 : self::$users[$user]);
    }

    /**
     * @param array<string, string>            $headers
     * @param null|array<string, mixed>|string $json
     * @param array<string, string>            $query
     */
    protected function dispatch(string $method, string $path, array $headers = [], array|string|null $json = null, array $query = []): WP_REST_Response
    {
        $request = new WP_REST_Request($method, self::NS . $path);
        $request->set_query_params($query);

        foreach ($headers as $name => $value) {
            $request->set_header($name, $value);
        }

        if ($json !== null) {
            $request->set_header('Content-Type', 'application/json');
            $request->set_body(\is_string($json) ? $json : (string) wp_json_encode($json));
        }

        $server = rest_get_server();

        return apply_filters('rest_post_dispatch', rest_ensure_response($server->dispatch($request)), $server, $request);
    }

    /**
     * @return array<string, string>
     */
    protected function nonce(): array
    {
        return ['X-WP-Nonce' => wp_create_nonce('wp_rest')];
    }

    /**
     * The error code of a WordPress REST error response.
     */
    protected function code(WP_REST_Response $response): ?string
    {
        $data = $response->get_data();

        return \is_array($data) && \is_string($data['error'] ?? null) ? $data['error'] : null;
    }

    protected function logger(): RecordingLogger
    {
        $logger = RestFixtureKernel::get(RestFixtureKernel::LOGGER_ID);
        self::assertInstanceOf(RecordingLogger::class, $logger);

        return $logger;
    }
}
