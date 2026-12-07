<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Http;

use Middag\WordPress\Http\WpRequestFactory;
use Middag\WordPress\Http\WpRestKernel;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Tests\Bus\Fixture\RecordingLogger;
use Middag\WordPress\Tests\Runtime\Fixture\AccessKit\KitController;
use PhpToken;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use RuntimeException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\TerminableInterface;
use WP_REST_Response;

/**
 * `WpRestKernel::handle()` (WP-007, rules 7 to 9): one conversion, the
 * plugin's framework kernel with `_controller` set, the response converted
 * back, a body WordPress cannot echo served through `rest_pre_serve_request`
 * by the emitter, and `terminate()` once on `shutdown`.
 *
 * @internal
 */
#[CoversClass(WpRestKernel::class)]
final class WpRestKernelHandleTest extends TestCase
{
    protected function setUp(): void
    {
        WpKernel::resetAll();
        $GLOBALS['__wp_test_filters'] = [];
        $GLOBALS['__wp_test_actions'] = [];
        $GLOBALS['__wp_test_rest_routes'] = [];
        $GLOBALS['__wp_test_did_action'] = ['init' => 1];
        $GLOBALS['__wp_test_options'] = ['home' => 'https://example.test', 'siteurl' => 'https://example.test'];
    }

    protected function tearDown(): void
    {
        WpKernel::resetAll();
        unset($GLOBALS['__wp_test_filters'], $GLOBALS['__wp_test_actions'], $GLOBALS['__wp_test_rest_routes'], $GLOBALS['__wp_test_did_action'], $GLOBALS['__wp_test_options'], $GLOBALS['__wp_test_serving_rest'], $GLOBALS['wp'], $_SERVER['REQUEST_METHOD']);
    }

    #[Test]
    public function registersItsTwoFiltersOnce(): void
    {
        $kernel = RestKernelHarness::kernel();
        $kernel->registerRoute('acme/v1', '/one', ['GET'], KitController::class, 'open');
        $kernel->registerRoute('acme/v1', '/two', ['GET'], KitController::class, 'open');

        $authentication = $GLOBALS['__wp_test_filters']['rest_authentication_errors'] ?? [];
        self::assertCount(1, $authentication, 'rest_authentication_errors is added once, whatever the routes');
        self::assertSame(100, $authentication[0]['priority']);

        $serve = $GLOBALS['__wp_test_filters']['rest_pre_serve_request'] ?? [];
        self::assertCount(2, $serve, 'the CORS headers and the served body, each once');
        self::assertCount(2, $GLOBALS['__wp_test_rest_routes']);
    }

    #[Test]
    public function handleBuildsTheRequestAndRunsThePluginKernel(): void
    {
        $seen = [];
        $kernel = RestKernelHarness::kernel(http: RestKernelHarness::http(static function (Request $request) use (&$seen): Response {
            $seen[] = $request;

            return new JsonResponse(['ok' => true]);
        }));
        $rest = new ConfigurableRestRequest();
        $rest->urlParams = ['id' => '42'];

        $kernel->handle(KitController::class, 'open', $rest);

        self::assertCount(1, $seen, "one handling by the plugin's framework kernel");
        self::assertSame($rest, $seen[0]->attributes->get(WpRequestFactory::REST_REQUEST_ATTRIBUTE), 'converted once by the factory from the object WordPress handed over');
        self::assertSame('42', $seen[0]->attributes->get('id'));
    }

    #[Test]
    public function argumentsComeFromTheArgumentResolver(): void
    {
        $seen = null;
        $kernel = RestKernelHarness::kernel(http: RestKernelHarness::http(static function (Request $request) use (&$seen): Response {
            $seen = $request;

            return new JsonResponse([]);
        }));
        $rest = new ConfigurableRestRequest();
        $rest->urlParams = ['id' => '7'];
        $rest->query = ['id' => 'shadow'];

        $kernel->handle(KitController::class, 'open', $rest);

        self::assertInstanceOf(Request::class, $seen);
        self::assertSame('7', $seen->attributes->get('id'), 'a capture is an attribute the framework ArgumentResolver reads by name; a query key never shadows it');
        $constructor = (new ReflectionClass(WpRestKernel::class))->getConstructor();
        self::assertNotNull($constructor);

        foreach ($constructor->getParameters() as $parameter) {
            self::assertStringNotContainsString('ArgumentResolver', (string) $parameter->getType(), 'the kernel resolves no argument itself');
        }
    }

    #[Test]
    public function noOwnMiddlewareChainOrInvocationExists(): void
    {
        $source = (string) file_get_contents((string) (new ReflectionClass(WpRestKernel::class))->getFileName());
        $code = implode('', array_map(
            static fn (PhpToken $token): string => $token->is([T_COMMENT, T_DOC_COMMENT]) ? '' : $token->text,
            PhpToken::tokenize($source),
        ));

        foreach (['Middleware', 'call_user_func', 'ArgumentResolver', '->{$action}', '$controller->', 'new $controllerClass'] as $needle) {
            self::assertStringNotContainsString($needle, $code, $needle . ' would be a second invocation path beside the framework kernel');
        }

        self::assertFalse(interface_exists('Middag\WordPress\Http\Contract\RestRouteMiddlewareInterface'));
    }

    #[Test]
    public function controllerAttributeSkipsTheRouter(): void
    {
        $seen = null;
        $kernel = RestKernelHarness::kernel(http: RestKernelHarness::http(static function (Request $request) use (&$seen): Response {
            $seen = $request;

            return new JsonResponse([]);
        }));

        $kernel->handle(KitController::class, 'open', new ConfigurableRestRequest());

        self::assertInstanceOf(Request::class, $seen);
        // RouterListener::onKernelRequest() returns when `_controller` is set.
        self::assertSame([KitController::class, 'open'], $seen->attributes->get('_controller'));
    }

    #[Test]
    public function jsonResponseBecomesRestData(): void
    {
        $kernel = RestKernelHarness::kernel(http: RestKernelHarness::http(static fn (): Response => new JsonResponse(['id' => 7, 'name' => 'seven'], 201, ['X-Acme' => 'yes'])));

        $response = $kernel->handle(KitController::class, 'open', new ConfigurableRestRequest());

        self::assertSame(['id' => 7, 'name' => 'seven'], $response->get_data(), 'decoded, so _fields, _embed and rest_post_dispatch still work');
        self::assertSame(201, $response->get_status());
        self::assertSame('yes', $response->get_headers()['X-Acme'] ?? null);
        self::assertFalse($kernel->serve(false, $response), 'WordPress serves JSON itself');
    }

    #[Test]
    public function nonJsonResponseIsServedThroughRestPreServeRequest(): void
    {
        $sapi = new RecordingEmitter();
        $kernel = RestKernelHarness::kernel(http: RestKernelHarness::http(static fn (): Response => new Response('plain text', 200, ['Content-Type' => 'text/plain'])), emitter: $sapi->emitter());

        $response = $kernel->handle(KitController::class, 'open', new ConfigurableRestRequest());
        self::assertNull($response->get_data());

        $served = null;
        $sapi->capture(static function () use ($kernel, $response, &$served): void {
            $served = $kernel->serve(false, $response);
        });

        self::assertTrue($served, 'WordPress echoes nothing');
        self::assertSame('plain text', $sapi->body);
        self::assertSame(['text/plain'], $sapi->headers['Content-Type'] ?? null);
    }

    #[Test]
    public function aFailedServeIsLoggedAndNeverRethrown(): void
    {
        $sapi = new RecordingEmitter();
        $logger = new RecordingLogger();
        $kernel = RestKernelHarness::kernel(logger: $logger, http: RestKernelHarness::http(static fn (): Response => new Response('plain', 200, ['Content-Type' => 'text/plain'])), emitter: $sapi->emitter());
        $response = $kernel->handle(KitController::class, 'open', new ConfigurableRestRequest());
        RecordingEmitter::$failure = new RuntimeException('the SAPI failed');

        $served = null;
        $sapi->capture(static function () use ($kernel, $response, &$served): void {
            $served = $kernel->serve(false, $response);
        });

        self::assertTrue($served, 'WordPress echoes nothing after a partial emit');
        self::assertContains('The REST response could not be emitted: {exception}', array_column($logger->records, 'message'));
    }

    #[Test]
    public function streamedResponseStreams(): void
    {
        $sapi = new RecordingEmitter();
        $chunks = [];
        $kernel = RestKernelHarness::kernel(http: RestKernelHarness::http(static function () use (&$chunks): Response {
            return new StreamedResponse(static function () use (&$chunks): void {
                foreach (['a', 'b', 'c'] as $chunk) {
                    $chunks[] = $chunk;
                    echo $chunk;
                }
            });
        }), emitter: $sapi->emitter());

        $response = $kernel->handle(KitController::class, 'open', new ConfigurableRestRequest());
        self::assertSame([], $chunks, 'nothing streams before WordPress serves the response');

        $sapi->capture(static function () use ($kernel, $response): void {
            $kernel->serve(false, $response);
        });

        self::assertSame(['a', 'b', 'c'], $chunks);
        self::assertSame('abc', $sapi->body);
    }

    #[Test]
    public function terminateRunsOnShutdownOnce(): void
    {
        $http = new class implements HttpKernelInterface, TerminableInterface {
            public int $terminated = 0;

            public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = true): JsonResponse
            {
                return new JsonResponse(['type' => $type]);
            }

            public function terminate(Request $request, Response $response): void
            {
                ++$this->terminated;
            }
        };
        $kernel = RestKernelHarness::kernel(http: $http);
        // A request WordPress serves as REST: its first dispatch is the outermost route.
        $GLOBALS['__wp_test_serving_rest'] = true;
        $GLOBALS['wp'] = (object) ['query_vars' => ['rest_route' => '/kit/v1/open']];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $outermost = new ConfigurableRestRequest();
        $outermost->set_route('/kit/v1/open');

        $kernel->recordOutermost(null, null, $outermost);

        $main = $kernel->handle(KitController::class, 'open', $outermost);
        $next = $kernel->handle(KitController::class, 'open', new ConfigurableRestRequest());
        self::assertSame(['type' => HttpKernelInterface::MAIN_REQUEST], $main->get_data());
        self::assertSame(['type' => HttpKernelInterface::SUB_REQUEST], $next->get_data(), 'one main request per process: the second handling is not the outermost dispatch');
        self::assertSame(0, $http->terminated, 'nothing terminates before the response is out');

        self::assertCount(1, $GLOBALS['__wp_test_actions']['shutdown'] ?? [], 'one terminate armed, for the main request only');
        do_action('shutdown');

        self::assertSame(1, $http->terminated);
        self::assertInstanceOf(WP_REST_Response::class, $main);
    }
}
