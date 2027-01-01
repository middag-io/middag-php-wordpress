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

use Middag\Framework\Http\Security\SafeRequest;
use Middag\WordPress\Http\WpRequestFactory;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Exception\JsonException;
use Symfony\Component\HttpFoundation\Request;

require_once __DIR__ . '/../stubs/wp-request-stubs.php';

/**
 * @internal
 */
final class WpRequestFactoryRestTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $saved = [];

    protected function setUp(): void
    {
        $this->saved = [
            'cookie' => $_COOKIE,
            'server' => $_SERVER,
            'options' => $GLOBALS['__wp_test_options'] ?? null,
            'did' => $GLOBALS['__wp_test_did_action'] ?? null,
        ];

        $_COOKIE = [];
        $_SERVER = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/wp-json/acme/v1/things/7'];
        $GLOBALS['__wp_test_options'] = ['home' => 'https://example.test', 'siteurl' => 'https://example.test/wp'];
        $GLOBALS['__wp_test_did_action'] = ['init' => 1];
    }

    protected function tearDown(): void
    {
        $_COOKIE = $this->saved['cookie'];
        $_SERVER = $this->saved['server'];
        $GLOBALS['__wp_test_options'] = $this->saved['options'];
        $GLOBALS['__wp_test_did_action'] = $this->saved['did'];
    }

    #[Test]
    public function cookiesAndServerAreCarried(): void
    {
        $_COOKIE = ['c' => "O\\'Reilly"];
        $_SERVER['HTTP_X_CUSTOM'] = 'a\\\b';
        $_SERVER['REMOTE_ADDR'] = '10.0.0.9';
        $rest = new ConfigurableRestRequest();
        $rest->set_method('POST');

        $request = (new WpRequestFactory())->fromRestRequest($rest);

        self::assertSame("O'Reilly", $request->cookies->get('c'));
        self::assertSame('a\b', $request->server->get('HTTP_X_CUSTOM'));
        self::assertSame('10.0.0.9', $request->server->get('REMOTE_ADDR'));
        self::assertSame('POST', $request->server->get('REQUEST_METHOD'));
        self::assertSame('https://example.test', $request->getSchemeAndHttpHost());
    }

    #[Test]
    public function aMethodOverrideIsTheRealMethod(): void
    {
        // WordPress already applied _method to its own get_method(); the real
        // request is a GET.
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $rest = new ConfigurableRestRequest();
        $rest->set_method('DELETE');

        $request = (new WpRequestFactory())->fromRestRequest($rest);

        self::assertSame('DELETE', $request->getRealMethod());
        self::assertSame('DELETE', $request->getMethod());
        self::assertFalse($request->isMethodSafe());
    }

    #[Test]
    public function aMethodWrittenInAWriteNeverMakesItARead(): void
    {
        $get = $_GET;

        try {
            foreach (['GET', 'get', 'HEAD', 'OPTIONS'] as $named) {
                foreach (['POST', 'PUT', 'DELETE'] as $physical) {
                    foreach (['query', 'header'] as $place) {
                        $_GET = $place === 'query' ? ['_method' => $named] : [];
                        $_SERVER['REQUEST_METHOD'] = $physical;
                        unset($_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE']);
                        $rest = new ConfigurableRestRequest();
                        $rest->set_method(strtoupper($named));

                        if ($place === 'header') {
                            $_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'] = $named;
                        }

                        foreach ([false, true] as $honours) {
                            $request = (new WpRequestFactory($honours))->fromRestRequest($rest);
                            $label = "{$physical} named {$named} in the {$place}";
                            self::assertSame($physical, $request->getMethod(), $label);
                            self::assertFalse(SafeRequest::check($request), $label);
                        }
                    }
                }
            }

            // A read a plugin asks for by itself, inside a write, stays a read.
            $_GET = [];
            unset($_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE']);
            $_SERVER['REQUEST_METHOD'] = 'POST';
            $inner = new ConfigurableRestRequest();
            $inner->set_method('GET');
            self::assertTrue(SafeRequest::check((new WpRequestFactory())->fromRestRequest($inner)));
        } finally {
            $_GET = $get;
        }
    }

    #[Test]
    public function routeCapturesGoToAttributesOnly(): void
    {
        $rest = new ConfigurableRestRequest();
        $rest->urlParams = ['id' => '7', 'slug' => 'abc'];

        $request = (new WpRequestFactory())->fromRestRequest($rest);

        self::assertSame('7', $request->attributes->get('id'));
        self::assertSame('abc', $request->attributes->get('slug'));
        self::assertFalse($request->query->has('id'));
        self::assertFalse($request->request->has('id'));
        self::assertSame('rest', $request->attributes->get(WpRequestFactory::SURFACE_ATTRIBUTE));
        self::assertSame($rest, $request->attributes->get(WpRequestFactory::REST_REQUEST_ATTRIBUTE));
        self::assertEqualsCanonicalizing(
            ['id', 'slug', WpRequestFactory::SURFACE_ATTRIBUTE, WpRequestFactory::REST_REQUEST_ATTRIBUTE],
            array_keys($request->attributes->all()),
        );
    }

    #[Test]
    public function aQueryOrBodyKeyNeverShadowsACapture(): void
    {
        $rest = new ConfigurableRestRequest();
        $rest->urlParams = ['id' => '7', WpRequestFactory::SURFACE_ATTRIBUTE => 'admin'];
        $rest->query = ['id' => '999', '_controller' => 'evil', WpRequestFactory::REST_REQUEST_ATTRIBUTE => 'x'];
        $rest->bodyParams = ['id' => '1000', '_route' => 'evil'];

        $request = (new WpRequestFactory())->fromRestRequest($rest);

        self::assertSame('7', $request->attributes->get('id'));
        self::assertSame('999', $request->query->get('id'));
        self::assertSame('1000', $request->request->get('id'));
        self::assertNull($request->attributes->get('_controller'));
        self::assertNull($request->attributes->get('_route'));
        // A capture cannot forge the factory's own attributes either.
        self::assertSame('rest', $request->attributes->get(WpRequestFactory::SURFACE_ATTRIBUTE));
        self::assertSame($rest, $request->attributes->get(WpRequestFactory::REST_REQUEST_ATTRIBUTE));
    }

    #[Test]
    public function bodyIsTheRawGetBody(): void
    {
        $raw = '{"name":"O\\\\\'Reilly","path":"a\\\\\\\b"}';
        $rest = new ConfigurableRestRequest();
        $rest->rawBody = $raw;
        $rest->restHeaders = ['content_type' => ['application/json']];

        $request = (new WpRequestFactory())->fromRestRequest($rest);

        self::assertSame($raw, $request->getContent());
        self::assertSame(['name' => "O\\'Reilly", 'path' => 'a\\\b'], $request->getPayload()->all());
        self::assertSame('application/json', $request->headers->get('content-type'));
    }

    #[Test]
    public function restBagsAreNotUnslashedAgain(): void
    {
        $rest = new ConfigurableRestRequest();
        $rest->query = ['q' => 'a\b'];
        $rest->bodyParams = ['p' => "O\\'Reilly"];
        $rest->urlParams = ['id' => 'a\b'];

        $request = (new WpRequestFactory())->fromRestRequest($rest);

        self::assertSame('a\b', $request->query->get('q'));
        self::assertSame("O\\'Reilly", $request->request->get('p'));
        self::assertSame('a\b', $request->attributes->get('id'));
    }

    #[Test]
    public function getParamIsNeverCalled(): void
    {
        // The double throws from get_param(), get_params() and get_json_params().
        $rest = new ConfigurableRestRequest();
        $rest->rawBody = '{"a":1}';
        $rest->restHeaders = ['content_type' => ['application/json']];

        $request = (new WpRequestFactory())->fromRestRequest($rest);

        self::assertSame(['a' => 1], $request->getPayload()->all());
    }

    #[Test]
    public function aForgedHostHeaderChangesNothingOnRest(): void
    {
        $_SERVER['HTTP_HOST'] = 'evil.test';
        $rest = new ConfigurableRestRequest();
        $rest->restHeaders = ['host' => ['evil.test'], 'x_forwarded_host' => ['evil.test']];

        $request = (new WpRequestFactory())->fromRestRequest($rest);

        self::assertSame('example.test', $request->getHost());
        self::assertSame('example.test', $request->headers->get('host'));
    }

    #[Test]
    public function forwardedHeadersNeverMoveTheOriginOnRestEvenWithTrustedProxies(): void
    {
        $_SERVER['REMOTE_ADDR'] = '10.0.0.1';
        Request::setTrustedProxies(['10.0.0.1'], Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_HOST | Request::HEADER_X_FORWARDED_PORT | Request::HEADER_X_FORWARDED_PROTO | Request::HEADER_X_FORWARDED_PREFIX | Request::HEADER_FORWARDED);

        try {
            $rest = new ConfigurableRestRequest();
            $rest->restHeaders = [
                'x_forwarded_host' => ['evil.test'],
                'x_forwarded_proto' => ['http'],
                'x_forwarded_port' => ['8080'],
                'forwarded' => ['host=evil.test'],
                'x_forwarded_for' => ['6.6.6.6'],
            ];

            $request = (new WpRequestFactory())->fromRestRequest($rest);

            self::assertSame('https://example.test', $request->getSchemeAndHttpHost());
            self::assertFalse($request->headers->has('x-forwarded-host'));
            self::assertFalse($request->headers->has('forwarded'));
            self::assertSame('6.6.6.6', $request->headers->get('x-forwarded-for'));
        } finally {
            Request::setTrustedProxies([], Request::HEADER_X_FORWARDED_FOR);
        }
    }

    #[Test]
    public function theMethodParameterIsPerRequestOnRest(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $rest = new ConfigurableRestRequest();
        $rest->bodyParams = ['_method' => 'PATCH'];
        $rest->set_method('POST');

        self::assertSame('PATCH', (new WpRequestFactory(honourMethodParameter: true))->fromRestRequest($rest)->getMethod());
        self::assertSame('POST', (new WpRequestFactory())->fromRestRequest($rest)->getMethod());
        self::assertFalse(Request::getHttpMethodParameterOverride());
    }

    #[Test]
    public function invalidJsonBodyAnswers400(): void
    {
        $rest = new ConfigurableRestRequest();
        $rest->set_method('POST');
        $rest->rawBody = '{not json';
        $rest->restHeaders = ['content_type' => ['application/json']];

        $request = (new WpRequestFactory())->fromRestRequest($rest);

        self::assertSame(400, KernelStatus::of($request, static fn (Request $request): array => $request->getPayload()->all()));
    }

    #[Test]
    public function anInvalidJsonBodyMakesGetPayloadThrow(): void
    {
        $rest = new ConfigurableRestRequest();
        $rest->rawBody = '{not json';
        $rest->restHeaders = ['content_type' => ['application/json']];

        $request = (new WpRequestFactory())->fromRestRequest($rest);

        $this->expectException(JsonException::class);

        $request->getPayload();
    }
}
