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

use LogicException;
use Middag\WordPress\Http\WpRequestFactory;
use Middag\WordPress\Http\WpSurface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Symfony\Component\HttpFoundation\Exception\JsonException;
use Symfony\Component\HttpFoundation\Exception\SuspiciousOperationException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;

require_once __DIR__ . '/../stubs/wp-request-stubs.php';

/**
 * @internal
 */
#[CoversClass(WpRequestFactory::class)]
final class WpRequestFactoryTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $saved = [];

    protected function setUp(): void
    {
        $this->saved = [
            'get' => $_GET,
            'post' => $_POST,
            'cookie' => $_COOKIE,
            'server' => $_SERVER,
            'files' => $_FILES,
            'options' => $GLOBALS['__wp_test_options'] ?? null,
            'did' => $GLOBALS['__wp_test_did_action'] ?? null,
            'ssl' => $GLOBALS['__wp_test_is_ssl'] ?? null,
        ];
        $_GET = [];
        $_POST = [];
        $_COOKIE = [];
        $_FILES = [];
        $_SERVER = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/wp-admin/admin.php'];
        $GLOBALS['__wp_test_options'] = ['home' => 'https://example.test', 'siteurl' => 'https://example.test/wp'];
        $GLOBALS['__wp_test_did_action'] = ['init' => 1];
        $GLOBALS['__wp_test_is_ssl'] = false;
    }

    protected function tearDown(): void
    {
        $_GET = $this->saved['get'];
        $_POST = $this->saved['post'];
        $_COOKIE = $this->saved['cookie'];
        $_SERVER = $this->saved['server'];
        $_FILES = $this->saved['files'];
        $GLOBALS['__wp_test_options'] = $this->saved['options'];
        $GLOBALS['__wp_test_did_action'] = $this->saved['did'];
        $GLOBALS['__wp_test_is_ssl'] = $this->saved['ssl'];

        $flag = new ReflectionProperty(Request::class, 'httpMethodParameterOverride');
        $flag->setValue(null, false);
        Request::setTrustedProxies([], Request::HEADER_X_FORWARDED_FOR);
        FakePhpInputWrapper::restore();
    }

    #[Test]
    public function fromGlobalsUnslashesQueryBodyCookiesAndServer(): void
    {
        $_GET = ['q' => "O\\'Reilly", 'p' => 'a\\\b', 'n' => ['k' => "O\\'Reilly"]];
        $_POST = ['q' => "O\\'Reilly", 'p' => 'a\\\b'];
        $_COOKIE = ['c' => "O\\'Reilly", 'd' => 'a\\\b'];
        $_SERVER['HTTP_X_NAME'] = "O\\'Reilly";
        $_SERVER['HTTP_X_PATH'] = 'a\\\b';

        $request = (new WpRequestFactory())->fromGlobals(WpSurface::Front);

        self::assertSame("O'Reilly", $request->query->get('q'));
        self::assertSame('a\b', $request->query->get('p'));
        self::assertSame(['k' => "O'Reilly"], $request->query->all('n'));
        self::assertSame("O'Reilly", $request->request->get('q'));
        self::assertSame('a\b', $request->request->get('p'));
        self::assertSame("O'Reilly", $request->cookies->get('c'));
        self::assertSame('a\b', $request->cookies->get('d'));
        self::assertSame("O'Reilly", $request->server->get('HTTP_X_NAME'));
        self::assertSame('a\b', $request->headers->get('x-path'));
    }

    #[Test]
    public function filesAndRawBodyAreNotUnslashed(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'wprf');
        $type = "text/O\\'x";
        $_FILES = ['f' => ['name' => 'a.txt', 'type' => $type, 'tmp_name' => $tmp, 'error' => \UPLOAD_ERR_OK, 'size' => 0]];
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['CONTENT_TYPE'] = 'application/json';
        $raw = '{"q":"O\\\\\'Reilly","p":"a\\\\\\\b"}';
        FakePhpInputWrapper::register($raw);

        try {
            $request = (new WpRequestFactory())->fromGlobals(WpSurface::Front);
            $file = $request->files->get('f');

            self::assertSame($raw, $request->getContent());
            self::assertInstanceOf(UploadedFile::class, $file);
            self::assertSame($type, $file->getClientMimeType());
        } finally {
            unlink($tmp);
        }
    }

    #[Test]
    public function fromGlobalsRefusesToRunBeforeInit(): void
    {
        $GLOBALS['__wp_test_did_action'] = [];

        $this->expectException(LogicException::class);

        (new WpRequestFactory())->fromGlobals(WpSurface::Admin);
    }

    #[Test]
    #[DataProvider('bodyMethods')]
    public function urlencodedPutDeleteAndPatchBodiesFillTheRequestBag(string $method): void
    {
        $_SERVER['REQUEST_METHOD'] = $method;
        $_SERVER['CONTENT_TYPE'] = 'application/x-www-form-urlencoded; charset=UTF-8';
        FakePhpInputWrapper::register('name=O%27Reilly&path=a%5Cb&list%5B%5D=1&list%5B%5D=2');

        $request = (new WpRequestFactory())->fromGlobals(WpSurface::Front);

        self::assertSame($method, $request->getMethod());
        self::assertSame("O'Reilly", $request->request->get('name'));
        self::assertSame('a\b', $request->request->get('path'));
        self::assertSame(['1', '2'], $request->request->all('list'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function bodyMethods(): iterable
    {
        yield 'PUT' => ['PUT'];

        yield 'PATCH' => ['PATCH'];

        yield 'DELETE' => ['DELETE'];
    }

    #[Test]
    public function aPostBodyIsNotParsedTwiceAndAJsonBodyIsLeftAlone(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'PUT';
        $_SERVER['CONTENT_TYPE'] = 'application/json';
        FakePhpInputWrapper::register('{"a":1}');

        $request = (new WpRequestFactory())->fromGlobals(WpSurface::Front);

        self::assertSame([], $request->request->all());
        self::assertSame(['a' => 1], $request->getPayload()->all());
    }

    #[Test]
    public function aMethodOverrideNeverTurnsAnUnsafeRequestIntoASafeOne(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'] = 'OPTIONS';

        $request = (new WpRequestFactory())->fromGlobals(WpSurface::Front);

        self::assertSame('OPTIONS', $request->getMethod());
        self::assertSame('POST', $request->getRealMethod());
        self::assertTrue($request->isMethodSafe());
        self::assertFalse($request->isMethodSafe() && \in_array($request->getRealMethod(), ['GET', 'HEAD', 'OPTIONS', 'TRACE'], true));
    }

    #[Test]
    public function theMethodParameterIsIgnoredUnlessThePluginTurnedItOn(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['_method' => 'DELETE'];

        self::assertSame('POST', (new WpRequestFactory())->fromGlobals(WpSurface::Front)->getMethod());
        self::assertSame('DELETE', (new WpRequestFactory(honourMethodParameter: true))->fromGlobals(WpSurface::Front)->getMethod());
    }

    #[Test]
    public function theOverrideHeaderWinsOverTheMethodParameter(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'] = 'PATCH';
        $_POST = ['_method' => 'DELETE'];

        self::assertSame('PATCH', (new WpRequestFactory(honourMethodParameter: true))->fromGlobals(WpSurface::Front)->getMethod());
        self::assertSame('PATCH', (new WpRequestFactory())->fromGlobals(WpSurface::Front)->getMethod());
    }

    #[Test]
    public function methodParameterIsPerRequestAndNeverTouchesTheProcessWideSwitch(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['_method' => 'PUT'];
        $_GET = ['_method' => 'DELETE'];

        $on = new WpRequestFactory(honourMethodParameter: true);
        $off = new WpRequestFactory();

        self::assertSame('PUT', $on->fromGlobals(WpSurface::Front)->getMethod());
        self::assertSame('POST', $off->fromGlobals(WpSurface::Front)->getMethod());
        self::assertFalse(Request::getHttpMethodParameterOverride());

        $_POST = [];

        self::assertSame('DELETE', $on->fromGlobals(WpSurface::Front)->getMethod());
        self::assertSame('POST', $off->fromGlobals(WpSurface::Front)->getMethod());

        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_POST = ['_method' => 'DELETE'];

        self::assertSame('GET', $on->fromGlobals(WpSurface::Front)->getMethod());
        self::assertFalse(Request::getHttpMethodParameterOverride());
    }

    #[Test]
    public function anInvalidMethodParameterThrowsOnGetMethod(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['_method' => 'GE T!'];

        $request = (new WpRequestFactory(honourMethodParameter: true))->fromGlobals(WpSurface::Front);

        $this->expectException(SuspiciousOperationException::class);

        $request->getMethod();
    }

    #[Test]
    public function trustedProxiesSetByOtherCodeDoNotMoveTheOrigin(): void
    {
        $_SERVER['REMOTE_ADDR'] = '10.0.0.1';
        $_SERVER['HTTP_X_FORWARDED_HOST'] = 'evil.test';
        $_SERVER['HTTP_X_FORWARDED_PROTO'] = 'http';
        $_SERVER['HTTP_X_FORWARDED_PORT'] = '8080';
        $_SERVER['HTTP_X_FORWARDED_PREFIX'] = '/evil';
        $_SERVER['HTTP_FORWARDED'] = 'host=evil.test;proto=http';
        $_SERVER['HTTP_X_FORWARDED_FOR'] = '6.6.6.6';

        Request::setTrustedProxies(['10.0.0.1', '127.0.0.1'], Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_HOST | Request::HEADER_X_FORWARDED_PORT | Request::HEADER_X_FORWARDED_PROTO | Request::HEADER_X_FORWARDED_PREFIX | Request::HEADER_FORWARDED);

        $request = (new WpRequestFactory())->fromGlobals(WpSurface::Front);

        self::assertSame('example.test', $request->getHost());
        self::assertTrue($request->isSecure());
        self::assertSame('https://example.test', $request->getSchemeAndHttpHost());
        self::assertSame(443, $request->getPort());
        self::assertSame('', $request->getBaseUrl());
        self::assertFalse($request->headers->has('x-forwarded-host'));
        self::assertFalse($request->headers->has('forwarded'));
        self::assertSame('6.6.6.6', $request->headers->get('x-forwarded-for'));
        self::assertSame('6.6.6.6', $request->getClientIp());
    }

    #[Test]
    public function anInvalidMethodOverrideThrowsOnGetMethod(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'] = 'GE T!';

        $request = (new WpRequestFactory())->fromGlobals(WpSurface::Front);

        $this->expectException(SuspiciousOperationException::class);

        $request->getMethod();
    }

    #[Test]
    public function anInvalidOverrideAnswers400(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'] = 'GE T!';

        $request = (new WpRequestFactory())->fromGlobals(WpSurface::Front);

        // The kernel answers 400; the admin and front entries answer it
        // before the kernel (AdminRouteRegistrarEntryTest::anInvalidMethodOverrideAnswers400AndNeverReachesTheFallback).
        self::assertSame(400, KernelStatus::of($request, static fn (Request $request): string => $request->getMethod()));
    }

    #[Test]
    public function anInvalidJsonBodyMakesGetPayloadThrow(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['CONTENT_TYPE'] = 'application/json';
        FakePhpInputWrapper::register('{not json');

        $request = (new WpRequestFactory())->fromGlobals(WpSurface::Front);

        $this->expectException(JsonException::class);

        $request->getPayload();
    }

    #[Test]
    public function forRouteRetargetsTheUriAndKeepsTheBags(): void
    {
        $_GET = ['page' => 'x', 'route' => '/things/1'];
        $_POST = ['a' => 'b'];
        $_COOKIE = ['c' => 'd'];
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $factory = new WpRequestFactory();
        $physical = $factory->fromGlobals(WpSurface::Admin);

        $routed = $factory->forRoute($physical, '/things/1');

        self::assertSame('/things/1', $routed->getPathInfo());
        self::assertSame($physical->getRequestUri(), $routed->getRequestUri(), "the request URI stays the browser's");
        self::assertSame($physical->query->all(), $routed->query->all());
        self::assertSame($physical->request->all(), $routed->request->all());
        self::assertSame($physical->cookies->all(), $routed->cookies->all());
        self::assertSame('POST', $routed->getMethod());
        self::assertSame('admin', $routed->attributes->get(WpRequestFactory::SURFACE_ATTRIBUTE));
        self::assertSame('/wp-admin/admin.php', $physical->getRequestUri());
    }

    #[Test]
    public function forRouteReadsThePathWhateverItSpells(): void
    {
        // A real server shape for wp-admin/admin.php: Symfony would strip a
        // base URL that ends in the script, or the script's directory.
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['SCRIPT_NAME'] = '/wp-admin/admin.php';
        $_SERVER['PHP_SELF'] = '/wp-admin/admin.php';
        $_SERVER['SCRIPT_FILENAME'] = ABSPATH . 'wp-admin/admin.php';
        $factory = new WpRequestFactory();
        $physical = $factory->fromGlobals(WpSurface::Admin);

        foreach (['/zzz/wp-admin/admin.php/things/open', '/things/x/wp-admin/admin.php/things/report', '/wp-admin/things/report', '/wp-admin/admin.php', '/things/1'] as $path) {
            $routed = $factory->forRoute($physical, $path);

            self::assertSame('', $routed->getBaseUrl(), $path);
            self::assertSame($path, $routed->getPathInfo(), $path);
        }

        self::assertSame('/wp-admin/admin.php', $physical->server->get('SCRIPT_NAME'));
    }

    #[Test]
    public function forRouteIgnoresTheIisRewriteKeys(): void
    {
        // IIS with URL Rewrite: Symfony reads UNENCODED_URL instead of
        // REQUEST_URI, so the routed request would read the physical URL.
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['IIS_WasUrlRewritten'] = '1';
        $_SERVER['UNENCODED_URL'] = '/things/report';
        $_SERVER['HTTP_X_ORIGINAL_URL'] = '/things/report';
        $_SERVER['HTTP_X_REWRITE_URL'] = '/things/report';
        $factory = new WpRequestFactory();
        $physical = $factory->fromGlobals(WpSurface::Admin);

        $routed = $factory->forRoute($physical, '/things/1');

        self::assertSame('/things/1', $routed->getPathInfo());
        self::assertSame('/things/report', $physical->getPathInfo());
    }

    #[Test]
    public function aRoutedRequestKeepsTheBrowsersUrlWithItsQuery(): void
    {
        // The URL the browser is on: an Inertia page carries it as its url,
        // and the client requests it again on the next visit (WP-007).
        $_GET = ['page' => 'acme', 'route' => '/tickets/new', 'step' => '2'];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/wp-admin/admin.php?page=acme&route=%2Ftickets%2Fnew&step=2';
        $_SERVER['SCRIPT_NAME'] = '/wp-admin/admin.php';
        $_SERVER['PHP_SELF'] = '/wp-admin/admin.php';
        $factory = new WpRequestFactory();
        $physical = $factory->fromGlobals(WpSurface::Admin);

        $routed = $factory->forRoute($physical, '/tickets/new');

        self::assertSame('/wp-admin/admin.php?page=acme&route=%2Ftickets%2Fnew&step=2', $routed->getRequestUri());
        self::assertSame('/tickets/new', $routed->getPathInfo(), 'the route matches on the route path');
        self::assertSame('', $routed->getBaseUrl());
        self::assertSame('2', $routed->query->get('step'));
    }

    #[Test]
    public function anAdminRouteKeepsTheSlugAndATablesNamespacedQuery(): void
    {
        // A table names its query under its own key (tickets[page], tickets[sort]),
        // so WordPress's `page` stays the plugin's menu slug.
        $_GET = ['page' => 'acme', 'route' => '/tickets', 'tickets' => ['page' => '2', 'sort' => 'title', 'direction' => 'desc', 'filter' => ['status' => 'open']]];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/wp-admin/admin.php?page=acme&route=%2Ftickets&tickets%5Bpage%5D=2&tickets%5Bsort%5D=title&tickets%5Bdirection%5D=desc&tickets%5Bfilter%5D%5Bstatus%5D=open';
        $_SERVER['SCRIPT_NAME'] = '/wp-admin/admin.php';
        $_SERVER['PHP_SELF'] = '/wp-admin/admin.php';
        $factory = new WpRequestFactory();
        $physical = $factory->fromGlobals(WpSurface::Admin);

        $routed = $factory->forRoute($physical, '/tickets');

        self::assertSame('acme', $routed->query->get('page'), 'the slug is not a table parameter');
        self::assertSame(['page' => '2', 'sort' => 'title', 'direction' => 'desc', 'filter' => ['status' => 'open']], $routed->query->all('tickets'));
        self::assertSame($_SERVER['REQUEST_URI'], $routed->getRequestUri(), "the Inertia url is the browser's, nested query included");
        self::assertSame('/tickets', $routed->getPathInfo());
    }

    #[Test]
    public function aFrontRouteKeepsATablesNamespacedQueryBesideWordPresssOwnVariables(): void
    {
        // On the front, WordPress reads paged, s and page itself; the table's keys stay under its own name.
        $_GET = ['paged' => '3', 's' => 'term', 'tickets' => ['page' => '2', 'search' => 'printer']];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/support/tickets?paged=3&s=term&tickets%5Bpage%5D=2&tickets%5Bsearch%5D=printer';
        $_SERVER['SCRIPT_NAME'] = '/index.php';
        $_SERVER['PHP_SELF'] = '/index.php';
        $factory = new WpRequestFactory();
        $physical = $factory->fromGlobals(WpSurface::Front);

        $routed = $factory->forRoute($physical, '/tickets');

        self::assertSame(['page' => '2', 'search' => 'printer'], $routed->query->all('tickets'));
        self::assertSame('3', $routed->query->get('paged'));
        self::assertSame('term', $routed->query->get('s'));
        self::assertSame($_SERVER['REQUEST_URI'], $routed->getRequestUri());
        self::assertSame('/tickets', $routed->getPathInfo());
    }

    #[Test]
    public function forRouteAppliesTheDispatchedMethodWithoutTouchingThePhysicalRequest(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $factory = new WpRequestFactory();
        $physical = $factory->fromGlobals(WpSurface::Admin);

        $routed = $factory->forRoute($physical, '/things/1', 'post');

        self::assertSame('POST', $routed->getMethod());
        self::assertSame('POST', $routed->server->get('REQUEST_METHOD'));
        self::assertSame('GET', $physical->getMethod());
        self::assertSame('GET', $physical->server->get('REQUEST_METHOD'));
        self::assertSame('GET', $factory->forRoute($physical, '/things/1')->getMethod());
    }

    #[Test]
    public function aMethodOverrideHeaderStillAppliesOnTopOfTheDispatchedPost(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'] = 'DELETE';
        $factory = new WpRequestFactory();

        $routed = $factory->forRoute($factory->fromGlobals(WpSurface::Admin), '/things/1', 'POST');

        self::assertSame('DELETE', $routed->getMethod());
    }

    #[Test]
    public function theOriginIsTheSiteUrlPerSurface(): void
    {
        $GLOBALS['__wp_test_options'] = ['home' => 'https://front.test:8443', 'siteurl' => 'http://admin.test'];
        $factory = new WpRequestFactory();

        $front = $factory->fromGlobals(WpSurface::Front);
        $rest = $factory->fromGlobals(WpSurface::Rest);
        $admin = $factory->fromGlobals(WpSurface::Admin);

        foreach ([$front, $rest] as $request) {
            self::assertTrue($request->isSecure());
            self::assertSame('front.test', $request->getHost());
            self::assertSame(8443, $request->getPort());
            self::assertSame('https://front.test:8443', $request->getSchemeAndHttpHost());
        }

        self::assertFalse($admin->isSecure());
        self::assertSame('http://admin.test', $admin->getSchemeAndHttpHost());
        self::assertSame(80, $admin->getPort());
    }

    #[Test]
    public function aForgedHostHeaderChangesNothing(): void
    {
        $_SERVER['HTTP_HOST'] = 'evil.test';
        $_SERVER['SERVER_NAME'] = 'evil.test';
        $_SERVER['SERVER_PORT'] = '1234';
        $_SERVER['HTTP_X_FORWARDED_HOST'] = 'evil.test';

        foreach (WpSurface::cases() as $surface) {
            $request = (new WpRequestFactory())->fromGlobals($surface);

            self::assertStringNotContainsString('evil.test', $request->getSchemeAndHttpHost());
            self::assertSame('example.test', $request->getHost());
            self::assertSame('example.test', $request->headers->get('host'));
        }
    }

    #[Test]
    public function siteurlDifferentFromHomeGivesEachSurfaceItsUrl(): void
    {
        $GLOBALS['__wp_test_options'] = ['home' => 'https://home.test', 'siteurl' => 'https://cms.home.test'];
        $factory = new WpRequestFactory();

        self::assertSame('https://home.test', $factory->fromGlobals(WpSurface::Front)->getSchemeAndHttpHost());
        self::assertSame('https://home.test', $factory->fromGlobals(WpSurface::Rest)->getSchemeAndHttpHost());
        self::assertSame('https://cms.home.test', $factory->fromGlobals(WpSurface::Admin)->getSchemeAndHttpHost());
    }

    #[Test]
    public function aTlsProxyWithIsSslFalseKeepsTheStoredScheme(): void
    {
        $GLOBALS['__wp_test_is_ssl'] = false;
        $GLOBALS['__wp_test_options'] = ['home' => 'http://example.test', 'siteurl' => 'http://example.test'];
        $_SERVER['HTTPS'] = 'on';
        $_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https';

        $request = (new WpRequestFactory())->fromGlobals(WpSurface::Front);

        self::assertFalse($request->isSecure());
        self::assertSame('http://example.test', $request->getSchemeAndHttpHost());

        $GLOBALS['__wp_test_options'] = ['home' => 'https://example.test', 'siteurl' => 'https://example.test'];
        unset($_SERVER['HTTPS']);
        $_SERVER['HTTP_X_FORWARDED_PROTO'] = 'http';

        self::assertTrue((new WpRequestFactory())->fromGlobals(WpSurface::Front)->isSecure());
    }

    #[Test]
    public function noTrustedProxyIsSet(): void
    {
        $_SERVER['REMOTE_ADDR'] = '10.0.0.1';
        $_SERVER['HTTP_X_FORWARDED_FOR'] = '6.6.6.6';

        $request = (new WpRequestFactory())->fromGlobals(WpSurface::Front);

        self::assertSame([], Request::getTrustedProxies());
        self::assertSame([], Request::getTrustedHosts());
        self::assertFalse($request->isFromTrustedProxy());
        self::assertSame('10.0.0.1', $request->getClientIp());
    }

    #[Test]
    public function anUnusableStoredUrlRefusesToBuildARequest(): void
    {
        $GLOBALS['__wp_test_options'] = ['home' => 'not a url', 'siteurl' => ''];

        $this->expectException(LogicException::class);

        (new WpRequestFactory())->fromGlobals(WpSurface::Front);
    }
}
