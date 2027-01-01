<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Http;

use Middag\WordPress\Runtime\WpDebug;
use Middag\WordPress\Tests\Integration\Http\Fixture\Rest\ItemsController;
use Middag\WordPress\Tests\Integration\Http\Fixture\RestFixtureKernel;
use PHPUnit\Framework\Attributes\Test;
use WP_REST_Request;

/**
 * The REST entry of a composed plugin on a real WordPress: both registrars
 * register through the REST kernel, the route callback runs the plugin's
 * framework kernel, and arguments come from the converted request.
 *
 * @internal
 */
final class RestEntryIntegrationTest extends RestFixtureTestCase
{
    #[Test]
    public function bothRegistrarsRegisterUnderTheComponentNamespace(): void
    {
        $routes = rest_get_server()->get_routes('rest-fixture/v1');

        foreach (['/items/(?P<id>\d+)', '/items', '/ping', '/hook', '/any', '/listed/(?P<id>\d+)'] as $path) {
            self::assertArrayHasKey(self::NS . $path, $routes, $path);
        }

        $this->as('viewer');
        $listed = $this->dispatch('GET', '/listed/3');

        self::assertSame(200, $listed->get_status());
        self::assertSame(['listed' => '3'], $listed->get_data());
    }

    #[Test]
    public function aRestFailureReachesTheRendererAsJson(): void
    {
        // WP-009 rule 2: a REST request reaches the renderer with $isJson
        // true, so a failure inside the kernel is the framework envelope.
        $response = $this->dispatch('GET', '/explode');

        self::assertSame(500, $response->get_status());
        $data = $response->get_data();
        self::assertIsArray($data);
        self::assertSame(['success' => false, 'error' => 'server_error', 'message' => 'Server Error', 'request' => $response->get_headers()['X-Request-Id'] ?? null], array_diff_key($data, ['debug' => true]), "the generic message, never the throwable's");

        // The detail of a 5xx follows the display of errors of this site (rule 3).
        if (WpDebug::fromConstants()->displayEnabled) {
            self::assertSame('The item store is down.', $data['debug']['message'] ?? null);
            self::assertStringStartsWith('#0 ', (string) ($data['debug']['trace'] ?? ''));
        } else {
            self::assertArrayNotHasKey('debug', $data);
        }

        self::assertStringContainsString('no-store', (string) ($response->get_headers()['Cache-Control'] ?? ''));
        self::assertSame(['explode'], ItemsController::$ran);
    }

    #[Test]
    public function aRestControllerOnTheBaseHasItsContainer(): void
    {
        // WP-001 rule 5: the REST base takes the container role, and the
        // plugin's container reaches it when the kernel builds it.
        $response = $this->dispatch('GET', '/container');

        self::assertSame(200, $response->get_status());
        self::assertSame(['kernel' => RestFixtureKernel::class], $response->get_data());
    }

    #[Test]
    public function aRouteWithoutMethodsIsRegisteredWithEveryMethod(): void
    {
        $endpoint = rest_get_server()->get_routes('rest-fixture/v1')[self::NS . '/any'][0];

        self::assertSame(['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], array_keys(array_filter($endpoint['methods'])));

        $this->as('viewer');

        foreach (['GET', 'PUT', 'PATCH', 'DELETE'] as $method) {
            $response = $this->dispatch($method, '/any', $this->nonce());
            self::assertSame(200, $response->get_status(), $method);
            self::assertSame(['method' => $method], $response->get_data(), $method);
        }
    }

    #[Test]
    public function argumentsComeFromTheConvertedRequestAndAQueryKeyNeverShadowsACapture(): void
    {
        $this->as('viewer');

        $response = $this->dispatch('GET', '/items/5', query: ['id' => '7']);

        self::assertSame(200, $response->get_status());
        self::assertSame(['id' => '5', 'query' => '7'], $response->get_data());
    }

    #[Test]
    public function anAnonymousCallerWithAnInvalidBodyGets401Never422(): void
    {
        foreach (['{"name": ""}', '{"name": "far too long for the twenty limit"}', '{"name": 42}', '[]'] as $body) {
            $response = $this->dispatch('POST', '/items', [], $body);

            self::assertSame(401, $response->get_status(), $body);
            self::assertSame('unauthorized', $this->code($response), $body);
        }

        // A body that is not JSON at all is refused by WordPress itself,
        // before any permission callback, with its own 400.
        $malformed = $this->dispatch('POST', '/items', [], '{not json');
        self::assertSame(400, $malformed->get_status());
        self::assertSame('rest_invalid_json', $malformed->get_data()['code'] ?? null);
        self::assertSame(__('Invalid JSON body passed.'), $malformed->get_data()['message'] ?? null, 'what WordPress says, and not the name of the status');
        self::assertSame(['success', 'error', 'message', 'request'], \array_slice(array_keys($malformed->get_data()), 0, 4), 'in the envelope of the kernel, with what WordPress says beside it');

        self::assertSame([], ItemsController::$ran);

        // The same body from the editor, with the nonce, reaches the
        // argument resolver: the validation answer exists, after the gate.
        $this->as('editor');
        self::assertSame(422, $this->dispatch('POST', '/items', $this->nonce(), ['name' => ''])->get_status());
        self::assertSame(['name' => 'ok'], $this->dispatch('POST', '/items', $this->nonce(), ['name' => 'ok'])->get_data());
    }

    #[Test]
    public function aPublicRouteAnswersAnonymousCallersAndAWebhookOptsOutOfCsrf(): void
    {
        self::assertSame(['pong' => true], $this->dispatch('GET', '/ping')->get_data());
        self::assertSame(['received' => true], $this->dispatch('POST', '/hook', [], ['event' => 'x'])->get_data());
        self::assertSame(['ping', 'hook'], ItemsController::$ran);
    }

    #[Test]
    public function aRestActionDeclaringWpRestRequestReceivesTheObjectOfTheRouteCallback(): void
    {
        $this->as('viewer');

        $callbackRequest = null;
        $spy = static function (mixed $response, mixed $handler, mixed $request) use (&$callbackRequest): mixed {
            $callbackRequest = $request;

            return $response;
        };
        add_filter('rest_request_before_callbacks', $spy, 10, 3);

        try {
            $request = new WP_REST_Request('GET', self::NS . '/rest/9');
            $server = rest_get_server();
            $response = rest_ensure_response($server->dispatch($request));
        } finally {
            remove_filter('rest_request_before_callbacks', $spy, 10);
        }

        self::assertSame(200, $response->get_status(), (string) wp_json_encode($response->get_data()));
        self::assertSame(['route' => self::NS . '/rest/9', 'id' => '9'], $response->get_data());
        self::assertSame(['rest'], ItemsController::$ran);
        self::assertSame($request, $callbackRequest, 'WordPress hands the dispatched request to the route callback.');
        self::assertSame($callbackRequest, ItemsController::$received, 'The action gets the very WP_REST_Request of the route callback.');
    }
}
