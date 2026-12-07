<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Http\Session;

use Closure;
use Middag\Framework\Http\Session\HostSession;
use Middag\Framework\Http\Session\HostSessionInactiveException;
use Middag\Framework\Http\Session\RequestSessionListener;
use Middag\WordPress\Http\Session\WpSessionResponseListener;
use Middag\WordPress\Http\Session\WpSessionStorage;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver;
use Symfony\Component\HttpKernel\Controller\ControllerResolver;
use Symfony\Component\HttpKernel\EventListener\AbstractSessionListener;
use Symfony\Component\HttpKernel\HttpKernel;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * The session is written once, at the end of the plugin's outermost
 * handling, main or sub-request, and its cookie leaves with that response
 * (WP-013, "The listener that writes the session").
 *
 * @internal
 */
#[CoversClass(WpSessionResponseListener::class)]
#[CoversClass(WpSessionStorage::class)]
final class WpSessionResponseListenerTest extends SessionTestCase
{
    private WpSessionStorage $storage;

    private HostSession $session;

    private HttpKernel $kernel;

    protected function setUp(): void
    {
        parent::setUp();
        $this->storage = $this->storage();
        $this->session = $this->session($this->storage);

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(KernelEvents::REQUEST, new RequestSessionListener($this->session, $this->storage), 128);
        $dispatcher->addListener(KernelEvents::RESPONSE, [new WpSessionResponseListener($this->storage, $this->stack), 'onKernelResponse'], WpSessionResponseListener::PRIORITY);

        $this->kernel = new HttpKernel($dispatcher, new ControllerResolver(), $this->stack, new ArgumentResolver());
    }

    #[Test]
    public function theListenerRunsAfterTheCacheControlListener(): void
    {
        $attribute = (new ReflectionMethod(WpSessionResponseListener::class, 'onKernelResponse'))->getAttributes(AsEventListener::class)[0]->newInstance();

        self::assertSame(KernelEvents::RESPONSE, $attribute->event);
        self::assertSame(-1001, $attribute->priority);
    }

    #[Test]
    public function aGuestSubRequestPersistsItsOwnSession(): void
    {
        // A guest plugin inside another plugin's page: its own stack is
        // empty, so its sub-request is depth 0 of its stack.
        $response = $this->handle(static function (Request $request): Response {
            $request->getSession()->set('guest', 'saved');

            return new Response('fragment');
        }, HttpKernelInterface::SUB_REQUEST);

        self::assertSame([], $response->headers->getCookies(), 'a sub-request response is never emitted');
        self::assertCount(1, $this->sent, 'the cookie left through header()');
        self::assertStringStartsWith($this->cookieName() . '=', $this->sent[0]);
        $id = $this->idOf(rawurldecode(explode(';', substr($this->sent[0], \strlen($this->cookieName()) + 1))[0]));
        self::assertSame('saved', $this->anonymousRecord($id)['data'][WpSessionStorage::bagKey(self::COMPONENT, 'attributes')]['guest'] ?? null);

        // A sub-request inside the outermost handling saves nothing itself.
        $token = $this->signIn('alice');
        $seen = [];
        $this->handle(function (Request $request) use (&$seen, $token): Response {
            $request->getSession()->set('outer', 'yes');
            $this->kernel->handle(Request::create('/inner'), HttpKernelInterface::SUB_REQUEST);
            $seen[] = $this->loggedInRecord('alice', $token);

            return new Response('page');
        }, HttpKernelInterface::MAIN_REQUEST, static function (Request $request): Response {
            $request->getSession()->set('inner', 'yes');

            return new Response('inner');
        });

        self::assertSame([null], $seen, 'nothing was written when the inner handling ended');
        self::assertSame(['outer' => 'yes', 'inner' => 'yes'], $this->loggedInRecord('alice', $token)['data'][WpSessionStorage::bagKey(self::COMPONENT, 'attributes')] ?? null);
    }

    #[Test]
    public function aSubRequestThatUsedTheSessionIsMarkedPrivate(): void
    {
        // FW-016: the framework's session cache control runs on the main
        // request only; the adapter keeps a sub-request that used the session
        // out of shared caches.
        $used = $this->handle(static function (Request $request): Response {
            $request->getSession()->set('guest', 'saved');

            return new Response('fragment', 200, ['Cache-Control' => 'public, max-age=600, s-maxage=600']);
        }, HttpKernelInterface::SUB_REQUEST);

        self::assertTrue($used->headers->hasCacheControlDirective('private'));
        self::assertSame('0', $used->headers->getCacheControlDirective('max-age'));
        self::assertTrue($used->headers->hasCacheControlDirective('must-revalidate'));
        self::assertFalse($used->headers->hasCacheControlDirective('public'));
        self::assertFalse($used->headers->hasCacheControlDirective('s-maxage'));
    }

    #[Test]
    public function aSubRequestThatOptedOutOrUsedNothingKeepsItsDirectives(): void
    {
        $optedOut = $this->handle(static function (Request $request): Response {
            $request->getSession()->set('guest', 'saved');

            return new Response('fragment', 200, ['Cache-Control' => 'public, max-age=600', AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER => 'true']);
        }, HttpKernelInterface::SUB_REQUEST);

        self::assertTrue($optedOut->headers->hasCacheControlDirective('public'), 'a route that opted out owns its cache control');
        self::assertFalse($optedOut->headers->has(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER), 'the opt-out header never leaves');
    }

    #[Test]
    public function aBatchItemPersistsTheSession(): void
    {
        $token = $this->signIn('alice');

        // The first item is the main request; the next ones are sub-requests
        // on the empty stack, as WpRestKernel handles them.
        foreach (['one' => HttpKernelInterface::MAIN_REQUEST, 'two' => HttpKernelInterface::SUB_REQUEST, 'three' => HttpKernelInterface::SUB_REQUEST] as $item => $type) {
            $this->handle(static function (Request $request) use ($item): Response {
                $request->getSession()->getFlashBag()->add('success', $item);

                return new Response($item);
            }, $type);
        }

        self::assertSame(['success' => ['one', 'two', 'three']], $this->loggedInRecord('alice', $token)['data'][WpSessionStorage::bagKey(self::COMPONENT, 'flashes')] ?? null);
    }

    #[Test]
    public function aNewAnonymousSessionAfterHeadersSentThrows(): void
    {
        $this->headersSent = true;

        try {
            $this->handle(static function (Request $request): Response {
                $request->getSession()->set('lost', 'write');

                return new Response();
            });
            self::fail('A cookie that can never leave is refused at the call site.');
        } catch (HostSessionInactiveException $hostSessionInactiveException) {
            self::assertStringContainsString('Headers were already sent', $hostSessionInactiveException->getMessage());
        }

        // An existing anonymous session needs no new cookie: it still works.
        $this->headersSent = false;
        $first = $this->handle(static function (Request $request): Response {
            $request->getSession()->set('note', 'first');

            return new Response();
        });
        $value = (string) ($first->headers->getCookies()[0] ?? null)?->getValue();
        $this->headersSent = true;
        $response = $this->handle(static function (Request $request): Response {
            $request->getSession()->set('note', 'second');

            return new Response();
        }, HttpKernelInterface::MAIN_REQUEST, null, [$this->cookieName() => $value]);

        self::assertSame([], $response->headers->getCookies());
        self::assertSame('second', $this->anonymousRecord($this->idOf($value))['data'][WpSessionStorage::bagKey(self::COMPONENT, 'attributes')]['note'] ?? null);
    }

    #[Test]
    public function theCookieRidesOnTheSameResponse(): void
    {
        $response = $this->handle(static function (Request $request): Response {
            $request->getSession()->getFlashBag()->add('success', 'posted');

            return new RedirectResponse('/form', Response::HTTP_SEE_OTHER);
        }, HttpKernelInterface::MAIN_REQUEST, null, [], 'POST');

        self::assertSame(303, $response->getStatusCode());
        $cookies = $response->headers->getCookies();
        self::assertCount(1, $cookies);
        self::assertSame($this->cookieName(), $cookies[0]->getName());
        self::assertSame([], $this->sent, 'the main response carries it; nothing is sent beside it');
        self::assertSame(['success' => ['posted']], $this->anonymousRecord($this->idOf((string) $cookies[0]->getValue()))['data'][WpSessionStorage::bagKey(self::COMPONENT, 'flashes')] ?? null);
    }

    #[Test]
    public function aNeverStartedSessionIsLeftAlone(): void
    {
        $writes = 0;
        $count = static function (string $sql) use (&$writes): string {
            $writes += str_contains($sql, 'middaglib') ? 1 : 0;

            return $sql;
        };
        add_filter('query', $count);

        $response = $this->handle(static fn (): Response => new Response('static'));
        remove_filter('query', $count);

        self::assertFalse($this->storage->isStarted());
        self::assertSame([], $response->headers->getCookies());
        self::assertSame([], $this->sent);
        self::assertSame(0, $writes);
    }

    /**
     * @param array<string, string> $cookies
     */
    private function handle(Closure $controller, int $type = HttpKernelInterface::MAIN_REQUEST, ?Closure $inner = null, array $cookies = [], string $method = 'GET'): Response
    {
        $request = Request::create('https://example.org/page', $method, cookies: $cookies);
        $request->attributes->set('_controller', $controller);

        if ($inner instanceof Closure) {
            $this->kernel = $this->withInner($inner);
        }

        $response = $this->kernel->handle($request, $type, false);
        $this->kernel->terminate($request, $response);

        return $response;
    }

    /**
     * The kernel of the test, with the controller of every request to `/inner`.
     */
    private function withInner(Closure $inner): HttpKernel
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(KernelEvents::REQUEST, new RequestSessionListener($this->session, $this->storage), 128);
        $dispatcher->addListener(KernelEvents::REQUEST, static function ($event) use ($inner): void {
            if ($event->getRequest()->getPathInfo() === '/inner') {
                $event->getRequest()->attributes->set('_controller', $inner);
            }
        }, 64);
        $dispatcher->addListener(KernelEvents::RESPONSE, [new WpSessionResponseListener($this->storage, $this->stack), 'onKernelResponse'], WpSessionResponseListener::PRIORITY);

        return new HttpKernel($dispatcher, new ControllerResolver(), $this->stack, new ArgumentResolver());
    }
}
