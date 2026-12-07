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
use Middag\Framework\Http\Contract\ResponseEmitterInterface;
use Middag\WordPress\Http\WpResponseEmitter;
use Middag\WordPress\Tests\Bus\Fixture\RecordingLogger;
use PhpToken;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;

/**
 * The emission rules of WP-007 (rules 11 and 12), over a recording SAPI; the
 * same rules run over a real web SAPI in WpResponseEmitterConformanceTest.
 *
 * @internal
 */
#[CoversClass(WpResponseEmitter::class)]
final class WpResponseEmitterTest extends TestCase
{
    #[Test]
    public function implementsTheFrameworkInterfaceOnly(): void
    {
        $class = new ReflectionClass(WpResponseEmitter::class);

        self::assertTrue($class->isFinal());
        self::assertSame([ResponseEmitterInterface::class], $class->getInterfaceNames());
        self::assertFalse($class->hasMethod('terminate'), 'the entry ends the request, not the emitter');
    }

    #[Test]
    public function theStatusLineCarriesTheProtocolTheCodeAndItsText(): void
    {
        $sapi = new RecordingEmitter();

        $this->emit($sapi, new Response('', 418));

        self::assertSame(418, $sapi->status);
        self::assertCount(1, $sapi->statusLines);
        self::assertMatchesRegularExpression('~^HTTP/\d(\.\d)? 418 I\'m a teapot$~', $sapi->statusLines[0], 'a status line of its own, which replaces the one WordPress sent');
    }

    #[Test]
    public function theStatusLineIsSymfonysForAnUnknownOrACustomText(): void
    {
        $sapi = new RecordingEmitter();

        $this->emit($sapi, new Response('', 299));
        $this->emit($sapi, (new Response(''))->setStatusCode(299, 'Acme Custom'));
        $this->emit($sapi, (new Response(''))->setStatusCode(299, ''));

        self::assertStringEndsWith(' 299 unknown status', $sapi->statusLines[0]);
        self::assertStringEndsWith(' 299 Acme Custom', $sapi->statusLines[1]);
        self::assertStringEndsWith(' 299 ', $sapi->statusLines[2], 'RFC 9112: the SP before the reason phrase stays when the phrase is empty');
    }

    #[Test]
    public function everyHeaderLineCarriesTheResponseStatus(): void
    {
        $sapi = new RecordingEmitter();
        $response = new Response('', 202, ['Location' => '/jobs/7', 'WWW-Authenticate' => 'Bearer']);
        $response->headers->setCookie(Cookie::create('a', '1'));

        $this->emit($sapi, $response);

        self::assertNotSame([], $sapi->headerCodes);
        self::assertSame([202], array_values(array_unique($sapi->headerCodes)), 'PHP never rewrites it for Location (302) or WWW-Authenticate (401)');
    }

    #[Test]
    public function firstValueReplacesAndLaterValuesAppend(): void
    {
        $sapi = new RecordingEmitter();
        // What WordPress queued before the plugin ran.
        $sapi->header('X-Policy: preset', true);

        $response = new Response('');
        $response->headers->set('X-Policy', 'new');
        $response->headers->set('Vary', ['Accept', 'X-Inertia']);
        $this->emit($sapi, $response);

        self::assertSame(['new'], $sapi->headers['X-Policy']);
        self::assertSame(['Accept', 'X-Inertia'], $sapi->headers['Vary']);
    }

    #[Test]
    public function setCookieAlwaysAppends(): void
    {
        $sapi = new RecordingEmitter();
        $sapi->header('Set-Cookie: host=1', false);

        $response = new Response('');
        $response->headers->setCookie(Cookie::create('a', '1'));
        $response->headers->setCookie(Cookie::create('b', '2'));
        $this->emit($sapi, $response);

        self::assertCount(3, $sapi->headers['Set-Cookie']);
        self::assertSame('host=1', $sapi->headers['Set-Cookie'][0]);
        self::assertStringStartsWith('a=1', $sapi->headers['Set-Cookie'][1]);
        self::assertStringStartsWith('b=2', $sapi->headers['Set-Cookie'][2]);
    }

    #[Test]
    public function oneCacheControlReachesTheClient(): void
    {
        $sapi = new RecordingEmitter();
        // nocache_headers() of wp-admin/admin.php.
        $sapi->header('Cache-Control: no-cache, must-revalidate, max-age=0, no-store, private', true);

        $response = new Response('');
        $response->headers->set('Cache-Control', 'private, max-age=60');
        $this->emit($sapi, $response);

        self::assertCount(1, $sapi->headers['Cache-Control']);
        self::assertStringContainsString('max-age=60', $sapi->headers['Cache-Control'][0]);
    }

    #[Test]
    public function bodyGoesThroughSendContent(): void
    {
        $sapi = new RecordingEmitter();
        $response = new class('plain body') extends Response {
            public function __toString(): string
            {
                throw new LogicException('The emitter must not cast the response to a string.');
            }
        };

        $this->emit($sapi, $response);

        self::assertSame('plain body', $sapi->body);
    }

    #[Test]
    public function neverEndsTheRequest(): void
    {
        $source = (string) file_get_contents((string) (new ReflectionClass(WpResponseEmitter::class))->getFileName());
        $code = implode('', array_map(
            static fn (PhpToken $token): string => $token->is([T_COMMENT, T_DOC_COMMENT]) ? '' : $token->text,
            PhpToken::tokenize($source),
        ));

        foreach (['->send(', 'fastcgi_finish_request', 'flush(', 'exit', 'die(', 'ob_'] as $call) {
            self::assertStringNotContainsString($call, $code, $call . ' would end the request or touch a buffer WordPress owns');
        }

        $sapi = new RecordingEmitter();
        $this->emit($sapi, new Response('body'));
        self::assertSame('body', $sapi->body, 'emit() returned and wrote the body');
    }

    #[Test]
    public function headersAlreadySentSkipsHeadersAndKeepsTheBody(): void
    {
        $sapi = new RecordingEmitter();
        $sapi->sentAt = '/var/www/wp-admin/admin-header.php:14';

        $response = new Response('late body', 201, ['X-Late' => 'yes']);
        $response->headers->setCookie(Cookie::create('late', '1'));
        $this->emit($sapi, $response);

        self::assertNull($sapi->status);
        self::assertSame([], $sapi->headers);
        self::assertSame('late body', $sapi->body);
    }

    #[Test]
    public function headersAlreadySentLogsOneWarning(): void
    {
        $sapi = new RecordingEmitter();
        $sapi->sentAt = '/var/www/wp-includes/template.php:810';

        $logger = new RecordingLogger();

        $this->emit($sapi, new Response('x'), new WpResponseEmitter($logger, false, $sapi));

        self::assertCount(1, $logger->records);
        self::assertSame('warning', $logger->records[0]['level']);
        self::assertSame('/var/www/wp-includes/template.php:810', $logger->records[0]['context']['location']);
    }

    #[Test]
    public function inAdminShellLogsAtDebug(): void
    {
        $sapi = new RecordingEmitter();
        $sapi->sentAt = '/var/www/wp-admin/admin-header.php:14';

        $logger = new RecordingLogger();

        $this->emit($sapi, new Response('x'), new WpResponseEmitter($logger, true, $sapi));

        self::assertCount(1, $logger->records);
        self::assertSame('debug', $logger->records[0]['level']);
    }

    private function emit(RecordingEmitter $sapi, Response $response, ?WpResponseEmitter $emitter = null): void
    {
        $emitter ??= $sapi->emitter();
        $sapi->capture(static function () use ($emitter, $response): void {
            $emitter->emit($response);
        });
    }
}
