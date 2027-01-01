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

use LogicException;
use Middag\Framework\Http\Contract\ExceptionRendererInterface;
use Middag\Framework\Http\DefaultExceptionRenderer;
use Middag\Framework\Http\HttpKernelFactory;
use Middag\WordPress\Http\WpExceptionRenderer;
use Middag\WordPress\Http\WpRequestFactory;
use Middag\WordPress\Http\WpRequestId;
use Middag\WordPress\Runtime\WpBootstrap;
use Middag\WordPress\Runtime\WpComponentContext;
use Middag\WordPress\Runtime\WpDebug;
use Middag\WordPress\Runtime\WpPluginOptions;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * WP-009, rules 1 to 4: the renderer of WordPress.
 *
 * @internal
 */
final class WpExceptionRendererTest extends TestCase
{
    private const string SECRET = 'SQLSTATE[28000] access denied for user wp_secret@db';

    protected function tearDown(): void
    {
        unset($GLOBALS['__wp_test_is_admin'], $GLOBALS['__wp_test_doing_ajax']);
    }

    #[Test]
    public function isBoundAsTheFrameworkRenderer(): void
    {
        $builder = new ContainerBuilder();
        (new WpBootstrap(new WpComponentContext('acme', '1.0.0'), new WpPluginOptions(pluginFile: __DIR__ . '/acme.php', componentName: 'acme', tablePrefix: 'acme_')))->configure($builder);
        HttpKernelFactory::register($builder);

        $definition = $builder->findDefinition(ExceptionRendererInterface::class);
        self::assertSame(WpExceptionRenderer::class, $definition->getClass());
        $debug = $definition->getArgument(0);
        self::assertInstanceOf(Definition::class, $debug);
        self::assertSame([WpDebug::class, 'fromConstants'], $debug->getFactory(), 'built in the request, never compiled into the dump');

        // The parent holds debug off: it never adds a detail of its own.
        $renderer = new WpExceptionRenderer(new WpDebug(true, true));
        self::assertNull((new ReflectionProperty(DefaultExceptionRenderer::class, 'debug'))->getValue($renderer));
    }

    #[Test]
    public function jsonUsesTheEnvelope(): void
    {
        $response = $this->render(422, 'validation_failed', 'Invalid input', true);

        self::assertInstanceOf(JsonResponse::class, $response);
        self::assertSame(422, $response->getStatusCode());
        self::assertSame(['success' => false, 'error' => 'validation_failed', 'message' => 'Invalid input', 'request' => WpRequestId::current()], json_decode((string) $response->getContent(), true));
    }

    #[Test]
    public function adminGetsANoticeFragment(): void
    {
        $GLOBALS['__wp_test_is_admin'] = true;

        $response = $this->render(403, 'forbidden', 'Not for you', false);

        self::assertSame('<div class="notice notice-error"><p>Not for you</p><p><code>' . WpRequestId::current() . '</code></p></div>', $response->getContent());
        self::assertSame(403, $response->getStatusCode());
    }

    #[Test]
    public function frontGetsAnErrorPageDocument(): void
    {
        $response = $this->render(404, 'not_found', 'Not Found', false);

        self::assertStringStartsWith('<!DOCTYPE html>', (string) $response->getContent());
        self::assertStringContainsString('<body id="error-page">', (string) $response->getContent());
        self::assertStringContainsString('<p>Not Found</p>', (string) $response->getContent());
    }

    #[Test]
    public function unauthorizedOnTheFrontRedirectsToLogin(): void
    {
        $response = $this->render(401, 'unauthorized', 'Login required', false, Request::create('/orders/42?view=full'));

        self::assertSame(302, $response->getStatusCode());
        self::assertSame('http://example.test/wp-login.php?redirect_to=' . urlencode('/orders/42?view=full'), $response->headers->get('Location'));

        // A JSON client and the admin keep the 401.
        self::assertSame(401, $this->render(401, 'unauthorized', 'Login required', true)->getStatusCode());
        $GLOBALS['__wp_test_is_admin'] = true;
        self::assertSame(401, $this->render(401, 'unauthorized', 'Login required', false)->getStatusCode());
    }

    #[Test]
    public function theLoginReturnsToTheUrlTheBrowserRequestedNotTheRoutePath(): void
    {
        // A site in a subdirectory: the route is /orders/42, the browser is on /blog/orders/42.
        $routed = (new WpRequestFactory())->forRoute(Request::create('/blog/orders/42?view=full'), '/orders/42');
        self::assertSame('/orders/42', $routed->getPathInfo());

        $location = (string) $this->render(401, 'unauthorized', 'Login required', false, $routed)->headers->get('Location');

        self::assertSame('http://example.test/wp-login.php?redirect_to=' . urlencode('/blog/orders/42?view=full'), $location);
    }

    #[Test]
    public function loginRedirectIgnoresHeaders(): void
    {
        $request = Request::create('/orders/42', server: [
            'HTTP_X_ORIGINAL_URL' => '/evil',
            'HTTP_X_REWRITE_URL' => '/evil',
            'HTTP_X_FORWARDED_HOST' => 'evil.example',
            'HTTP_X_FORWARDED_PREFIX' => '/evil',
            'HTTP_REFERER' => 'https://evil.example/',
        ]);

        $location = (string) $this->render(401, 'unauthorized', 'Login required', false, $request)->headers->get('Location');

        self::assertSame('http://example.test/wp-login.php?redirect_to=' . urlencode('/orders/42'), $location);
        self::assertStringNotContainsString('evil', $location);
    }

    #[Test]
    public function escapesTheMessage(): void
    {
        $message = '<script>alert("x")</script> & \'q\'';

        $front = (string) $this->render(400, 'bad_request', $message, false)->getContent();
        $GLOBALS['__wp_test_is_admin'] = true;
        $admin = (string) $this->render(400, 'bad_request', $message, false)->getContent();

        foreach ([$front, $admin] as $body) {
            self::assertStringNotContainsString('<script>', $body);
            self::assertStringContainsString('&lt;script&gt;alert(&quot;x&quot;)&lt;/script&gt; &amp; &#039;q&#039;', $body);
        }
    }

    #[Test]
    public function detailOnlyForServerErrorsWithShowDetail(): void
    {
        $shown = new WpDebug(true, true);

        $json = json_decode((string) $this->render(500, 'server_error', self::SECRET, true, debug: $shown)->getContent(), true);
        self::assertIsArray($json);
        self::assertSame('Server Error', $json['message'], 'the message of a 5xx stays generic');
        self::assertSame(RuntimeException::class, $json['debug']['exception']);
        self::assertStringContainsString(self::SECRET, $json['debug']['message']);

        $html = (string) $this->render(503, 'service_unavailable', self::SECRET, false, debug: $shown)->getContent();
        self::assertStringContainsString('<pre>', $html);

        // A 4xx never carries detail, whatever the display says.
        $client = json_decode((string) $this->render(409, 'conflict', 'Conflict', true, debug: $shown)->getContent(), true);
        self::assertIsArray($client);
        self::assertArrayNotHasKey('debug', $client);
        self::assertStringNotContainsString('<pre>', (string) $this->render(409, 'conflict', 'Conflict', false, debug: $shown)->getContent());
    }

    #[Test]
    public function noDetailWhenDisplayIsOff(): void
    {
        // WP_DEBUG true with the display off: the usual "debug to the log".
        foreach ([new WpDebug(true, false), new WpDebug(false, false)] as $debug) {
            $json = (string) $this->render(500, 'server_error', self::SECRET, true, debug: $debug)->getContent();
            $html = (string) $this->render(500, 'server_error', self::SECRET, false, debug: $debug)->getContent();
            $GLOBALS['__wp_test_is_admin'] = true;
            $admin = (string) $this->render(500, 'server_error', self::SECRET, false, debug: $debug)->getContent();
            unset($GLOBALS['__wp_test_is_admin']);

            foreach ([$json, $html, $admin] as $body) {
                self::assertStringNotContainsString('SQLSTATE', $body, "a 5xx without the display never shows the throwable's message");
                self::assertStringNotContainsString('wp_secret', $body);
                self::assertStringNotContainsString(RuntimeException::class, $body);
                self::assertStringNotContainsString('.php', $body, 'no file and no trace');
            }

            self::assertSame(['success' => false, 'error' => 'server_error', 'message' => 'Server Error', 'request' => WpRequestId::current()], json_decode($json, true));
        }
    }

    #[Test]
    public function returnsAResponseOnly(): void
    {
        ob_start();
        $response = $this->render(500, 'server_error', self::SECRET, false, debug: new WpDebug(true, true));
        $output = (string) ob_get_clean();

        self::assertInstanceOf(Response::class, $response);
        self::assertSame('', $output, 'nothing is echoed');
        self::assertFalse(headers_sent() && \function_exists('xdebug_get_headers') && xdebug_get_headers() !== [], 'no header is sent');
    }

    #[Test]
    public function errorResponsesAreNoStore(): void
    {
        foreach ([[500, true], [404, false], [401, false], [403, true]] as [$status, $json]) {
            self::assertStringContainsString('no-store', (string) $this->render($status, 'error', 'x', $json)->headers->get('Cache-Control'));
        }
    }

    #[Test]
    public function displayIsReadAtRunTime(): void
    {
        $builder = new ContainerBuilder();
        (new WpBootstrap(new WpComponentContext('acme', '1.0.0'), new WpPluginOptions(pluginFile: __DIR__ . '/acme.php', componentName: 'acme', tablePrefix: 'acme_')))->configure($builder);
        HttpKernelFactory::register($builder);

        // The renderer's WpDebug is a factory call, evaluated when the
        // service is built in the request; no value of it is a parameter.
        $debug = $builder->findDefinition(ExceptionRendererInterface::class)->getArgument(0);
        self::assertInstanceOf(Definition::class, $debug);
        self::assertSame([], $debug->getArguments());

        foreach (array_keys($builder->getParameterBag()->all()) as $name) {
            self::assertStringNotContainsStringIgnoringCase('display', (string) $name);
        }

        self::assertTrue((new WpExceptionRenderer(new WpDebug(true, true)))->render(new LogicException('x'), Request::create('/'), 500, 'server_error', 'x', true)->getContent() !== (new WpExceptionRenderer(new WpDebug(true, false)))->render(new LogicException('x'), Request::create('/'), 500, 'server_error', 'x', true)->getContent());
    }

    private function render(int $status, string $code, string $message, bool $json, ?Request $request = null, ?WpDebug $debug = null): Response
    {
        return (new WpExceptionRenderer($debug ?? new WpDebug(false, false)))
            ->render(new RuntimeException(self::SECRET), $request ?? Request::create('/somewhere'), $status, $code, $message, $json);
    }
}
