<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Http\Inertia;

use LogicException;
use Middag\WordPress\Http\Inertia\InertiaAdapter;
use Middag\WordPress\Runtime\WpComponentContext;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * WP-001, rule 4: the adapter returns responses and never emits; WP-011: it
 * renders only for the request the listener recorded.
 *
 * @internal
 */
#[CoversClass(InertiaAdapter::class)]
final class InertiaAdapterRenderTest extends TestCase
{
    use InertiaHarness;

    #[Test]
    public function renderReturnsAResponseAndEmitsNothing(): void
    {
        $adapter = $this->serve(new WpComponentContext('middag', '5.0.0'), ['X-Inertia' => 'true']);

        ob_start();
        $response = $adapter->render('Dashboard', ['greeting' => 'hello']);
        self::assertSame('', ob_get_clean());

        self::assertSame('true', $response->headers->get('X-Inertia'));
        self::assertStringContainsString('X-Inertia', (string) $response->headers->get('Vary'));
        $page = self::page($response);
        self::assertSame('Dashboard', $page['component']);
        self::assertSame('hello', $page['props']['greeting']);
        self::assertStringEndsWith('5.0.0', $page['version']);
        self::assertSame('/wp-admin/admin.php?page=middag', $page['url']);
    }

    #[Test]
    public function locationReturnsA409ForAnInertiaRequestAndARedirectOtherwise(): void
    {
        $inertia = $this->serve(new WpComponentContext('middag', '5.0.0'), ['X-Inertia' => 'true'])->location('https://example.test/next');
        self::assertSame(409, $inertia->getStatusCode());
        self::assertSame('https://example.test/next', $inertia->headers->get('X-Inertia-Location'));

        $plain = $this->serve(new WpComponentContext('middag', '5.0.0'))->location('https://example.test/next');
        self::assertInstanceOf(RedirectResponse::class, $plain);
        self::assertSame('https://example.test/next', $plain->getTargetUrl());
    }

    #[Test]
    public function aSubRequestIsRefused(): void
    {
        $adapter = $this->serve(new WpComponentContext('middag', '5.0.0'));
        $sub = Request::create('/sub');
        $this->stack?->push($sub);
        $this->listener?->onRequest(new RequestEvent($this->kernelStub(), $sub, HttpKernelInterface::SUB_REQUEST));

        $this->expectException(LogicException::class);
        $adapter->render('Dashboard');
    }

    #[Test]
    public function partialReloadFiltersPropsToTheRequestedKeys(): void
    {
        $adapter = $this->serve(new WpComponentContext('middag', '5.0.0'), [
            'X-Inertia' => 'true',
            'X-Inertia-Partial-Component' => 'Dashboard',
            'X-Inertia-Partial-Data' => 'user',
        ]);

        $page = self::page($adapter->render('Dashboard', ['user' => 'Ada', 'stats' => [1, 2]]));
        self::assertArrayHasKey('user', $page['props']);
        self::assertArrayNotHasKey('stats', $page['props']);
    }

    #[Test]
    public function aFirstVisitIsTheComponentNamespacedMountNode(): void
    {
        $html = (string) $this->serve(new WpComponentContext('middag', '5.0.0'))->render('Dashboard')->getContent();

        self::assertStringContainsString('id="middag-app"', $html);
        self::assertStringContainsString('data-page=', $html);
    }

    #[Test]
    public function isInertiaRequestDetectsTheHeaderFlag(): void
    {
        self::assertTrue(InertiaAdapter::isInertiaRequest(Request::create('/', server: ['HTTP_X_INERTIA' => 'true'])));
        self::assertFalse(InertiaAdapter::isInertiaRequest(Request::create('/', server: ['HTTP_X_INERTIA' => 'false'])));
        self::assertFalse(InertiaAdapter::isInertiaRequest(Request::create('/')));
    }
}
