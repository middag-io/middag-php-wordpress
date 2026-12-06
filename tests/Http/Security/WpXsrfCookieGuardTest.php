<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Http\Security;

use Middag\Framework\Http\HttpKernelFactory;
use Middag\Framework\Http\Inertia\XsrfCookieListener;
use Middag\Framework\Http\Security\CsrfTokenShareListener;
use Middag\WordPress\Http\Security\WpXsrfCookieGuard;
use Middag\WordPress\Http\WpRequestFactory;
use Middag\WordPress\Http\WpSurface;
use Middag\WordPress\Tests\Admin\AdminEntryTestCase;
use Middag\WordPress\Tests\Runtime\Fixture\AdminKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * WP-004, rule 14: no `XSRF-TOKEN` cookie leaves a WordPress product.
 *
 * @internal
 */
#[CoversClass(WpXsrfCookieGuard::class)]
final class WpXsrfCookieGuardTest extends AdminEntryTestCase
{
    #[Test]
    public function theCookieIsRemovedFromEveryResponse(): void
    {
        // Every kind of response, on the main request and a sub-request.
        foreach ([new Response('x'), new JsonResponse(['a' => 1]), new RedirectResponse('/x'), new Response('', 403)] as $response) {
            foreach ([HttpKernelInterface::MAIN_REQUEST, HttpKernelInterface::SUB_REQUEST] as $type) {
                $response->headers->setCookie(Cookie::create(XsrfCookieListener::COOKIE, 'token'));
                $response->headers->setCookie(Cookie::create(XsrfCookieListener::COOKIE, 'token', 0, '/wp-admin'));
                $response->headers->setCookie(Cookie::create('other', 'kept'));

                (new WpXsrfCookieGuard())(new ResponseEvent($this->createStub(HttpKernelInterface::class), new Request(), $type, $response));

                self::assertSame(['other'], array_map(static fn (Cookie $cookie): string => $cookie->getName(), $response->headers->getCookies()));
            }
        }

        // In a booted product the framework's cookie listener writes the
        // cookie at -100, and the response of the kernel carries none.
        AdminKernel::$change = static function (ContainerBuilder $builder): void {
            self::useRecordingEmitter($builder);
            $builder->register('test.xsrf_cookie', XsrfCookieListener::class)
                ->addTag('kernel.event_listener', ['event' => 'kernel.response', 'method' => '__invoke', 'priority' => -100]);
        };
        $this->grant('things.view');
        $this->boot();

        $kernel = AdminKernel::get(HttpKernelFactory::KERNEL_ID);
        self::assertInstanceOf(HttpKernelInterface::class, $kernel);
        $request = Request::create('https://example.test/things');
        $request->attributes->set(WpRequestFactory::SURFACE_ATTRIBUTE, WpSurface::Front->value);
        $request->attributes->set(CsrfTokenShareListener::REQUEST_ATTRIBUTE, 'page-token');

        $response = $kernel->handle($request);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['things_seen'], array_map(static fn (Cookie $cookie): string => $cookie->getName(), $response->headers->getCookies()));
    }

    #[Test]
    public function theRequestAttributeIsNeverRemoved(): void
    {
        $request = new Request();
        $request->attributes->set(CsrfTokenShareListener::REQUEST_ATTRIBUTE, 'page-token');

        $response = new Response();
        $response->headers->setCookie(Cookie::create(XsrfCookieListener::COOKIE, 'page-token'));

        (new WpXsrfCookieGuard())(new ResponseEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST, $response));

        self::assertSame('page-token', $request->attributes->get(CsrfTokenShareListener::REQUEST_ATTRIBUTE));
        self::assertSame([], $response->headers->getCookies());
    }
}
