<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Http;

use Middag\Framework\Exception\ErrorCode;
use Middag\Framework\Http\Response\ErrorEnvelope;
use Middag\WordPress\Http\WpExceptionRenderer;
use Middag\WordPress\Http\WpRequestId;
use Middag\WordPress\Runtime\WpDebug;
use Middag\WordPress\Tests\Runtime\Fixture\AccessKit\KitController;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * WP-009 rule 2 and WP-007: every REST failure leaves as the framework
 * envelope. A failure outside the kernel answers the same envelope the
 * renderer writes for a 500 inside it, and a JSON body keeps an empty
 * object as `{}` through the conversion to `WP_REST_Response`.
 *
 * The failure inside the kernel, through a real plugin kernel on WordPress, is
 * `tests/Integration/Http/RestEntryIntegrationTest::aRestFailureReachesTheRendererAsJson`.
 *
 * @internal
 */
final class WpRestErrorEnvelopeTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['__wp_test_filters'] = [];
        $GLOBALS['__wp_test_actions'] = [];
        $GLOBALS['__wp_test_did_action'] = ['init' => 1];
        $GLOBALS['__wp_test_options'] = ['home' => 'https://example.test', 'siteurl' => 'https://example.test'];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__wp_test_filters'], $GLOBALS['__wp_test_actions'], $GLOBALS['__wp_test_rest_routes'], $GLOBALS['__wp_test_did_action'], $GLOBALS['__wp_test_options']);
    }

    #[Test]
    public function aFailureOutsideTheKernelIsTheRendererEnvelope(): void
    {
        $kernel = RestKernelHarness::kernel(withAuthenticator: false, withChecker: false, http: RestKernelHarness::http(static function (): never {
            throw new RuntimeException('The conversion failed.');
        }));

        $response = $kernel->handle(KitController::class, 'open', new ConfigurableRestRequest());

        $rendered = (new WpExceptionRenderer(new WpDebug(false, false)))->render(new RuntimeException('x'), Request::create('/'), 500, ErrorCode::resolve(500), Response::$statusTexts[500], true);
        self::assertSame(500, $response->get_status());
        self::assertSame(ErrorEnvelope::body(ErrorCode::resolve(500), 'Server Error') + ['request' => WpRequestId::current()], $response->get_data());
        self::assertSame(WpRequestId::current(), $response->get_headers()['X-Request-Id'] ?? null);
        self::assertSame(json_decode((string) $rendered->getContent(), true), $response->get_data(), 'the same body the renderer writes for a 500');
        self::assertFalse($response->get_data()['success'] ?? null);
        self::assertSame('no-store', $response->get_headers()['Cache-Control'] ?? null);
    }

    #[Test]
    public function anEmptyObjectStaysAnObject(): void
    {
        $kernel = RestKernelHarness::kernel(withAuthenticator: false, withChecker: false, http: RestKernelHarness::http(static fn (): Response => new JsonResponse(['a' => new stdClass(), 'b' => [], 'c' => ['d' => 1], 'e' => [new stdClass()]])));

        $data = $kernel->handle(KitController::class, 'open', new ConfigurableRestRequest())->get_data();

        self::assertIsArray($data);
        self::assertSame(['d' => 1], $data['c'], 'a non-empty object is an array, as WordPress data is');
        self::assertSame('{"a":{},"b":[],"c":{"d":1},"e":[{}]}', json_encode($data), 'WordPress encodes the data back with {} kept');
    }
}
