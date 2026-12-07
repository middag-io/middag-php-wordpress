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

use Middag\Framework\Http\Inertia\InertiaRequestListener;
use Middag\Framework\Http\Inertia\SharedPropsProviderInterface;
use Middag\WordPress\Http\Inertia\InertiaAdapter;
use Middag\WordPress\Http\Inertia\WpInertiaConfiguration;
use Middag\WordPress\Http\WpRequestFactory;
use Middag\WordPress\Http\WpSurface;
use Middag\WordPress\Runtime\WpComponentContext;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionNamedType;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

require_once __DIR__ . '/../../stubs/wp-request-stubs.php';

/**
 * WP-007, rule 6: the Inertia side reads the request the entry built through
 * `WpRequestFactory`: the shared props get that request, and the Inertia
 * detection reads its header bag, never the superglobals.
 *
 * @internal
 */
#[CoversClass(InertiaAdapter::class)]
final class InertiaSharedPropsRequestTest extends TestCase
{
    use InertiaHarness;

    protected function setUp(): void
    {
        $GLOBALS['__wp_test_did_action'] = ['init' => 1];
        $GLOBALS['__wp_test_options'] = ['home' => 'https://example.test', 'siteurl' => 'https://example.test'];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/wp-admin/admin.php?page=acme';
        $_GET = ['page' => 'acme'];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__wp_test_did_action'], $GLOBALS['__wp_test_options'], $_SERVER['HTTP_X_INERTIA'], $_SERVER['REQUEST_URI']);
        $_GET = [];
    }

    #[Test]
    public function sharedPropsReadTheRequestFromTheFactory(): void
    {
        $request = (new WpRequestFactory())->fromGlobals(WpSurface::Admin);
        $seen = [];
        $provider = new class($seen) implements SharedPropsProviderInterface {
            /** @param list<Request> $seen */
            public function __construct(private array &$seen) {}

            public function provide(Request $request): array
            {
                $this->seen[] = $request;

                return ['plugin' => 'acme'];
            }
        };
        $stack = new RequestStack();
        $stack->push($request);

        $listener = new InertiaRequestListener($stack, WpInertiaConfiguration::create(new WpComponentContext('acme', '1.0.0')), null, ['acme.props' => $provider]);

        $listener->onRequest(new RequestEvent($this->kernelStub(), $request, HttpKernelInterface::MAIN_REQUEST));
        (new InertiaAdapter(new WpComponentContext('acme', '1.0.0'), $stack, $listener))->render('Acme/Home');

        self::assertNotSame([], $seen);

        foreach ($seen as $read) {
            self::assertSame($request, $read, 'the request the factory built, not one from the superglobals');
            self::assertSame(WpSurface::Admin->value, $read->attributes->get(WpRequestFactory::SURFACE_ATTRIBUTE));
        }
    }

    #[Test]
    public function inertiaDetectionReadsTheHeaderBag(): void
    {
        $parameter = (new ReflectionMethod(InertiaAdapter::class, 'isInertiaRequest'))->getParameters()[0] ?? null;
        self::assertNotNull($parameter);
        $type = $parameter->getType();
        self::assertInstanceOf(ReflectionNamedType::class, $type);
        self::assertSame(Request::class, $type->getName(), 'the static array form is not part of the class');

        // A superglobal says Inertia; the request the factory built says not.
        $_SERVER['HTTP_X_INERTIA'] = 'true';
        $request = (new WpRequestFactory())->fromGlobals(WpSurface::Admin);
        $request->headers->remove('X-Inertia');

        self::assertFalse(InertiaAdapter::isInertiaRequest($request));

        $request->headers->set('X-Inertia', 'true');
        self::assertTrue(InertiaAdapter::isInertiaRequest($request));
    }
}
