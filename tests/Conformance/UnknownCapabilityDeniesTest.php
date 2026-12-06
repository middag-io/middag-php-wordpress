<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Conformance;

use Middag\Framework\Http\HttpKernelFactory;
use Middag\Framework\Http\Security\Conformance\UnknownCapabilityDeniesConformanceTestCase;
use Middag\WordPress\Http\WpRestKernel;
use Middag\WordPress\Http\WpSurface;
use Middag\WordPress\Security\WpCapabilityChecker;
use Middag\WordPress\Tests\Http\ConfigurableRestRequest;
use Middag\WordPress\Tests\Runtime\Fixture\AccessKit\KitController;
use Middag\WordPress\Tests\Runtime\Fixture\AccessKitKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use WP_Error;

/**
 * WP-006 S12, WP-008 rule 9: a capability key the product's map does not
 * hold is denied, never granted and never a failure. The framework's kit
 * runs against the compiled gate; through the REST permission callback, the
 * REST route and the kernel, a caller who holds every mapped capability
 * gets 403 `forbidden`, never 200 and never 500.
 *
 * @internal
 */
#[CoversClass(WpCapabilityChecker::class)]
final class UnknownCapabilityDeniesTest extends UnknownCapabilityDeniesConformanceTestCase
{
    use WpAccessKit;

    #[Test]
    public function anUnmappedKeyAnswers403(): void
    {
        KitController::$ran = [];
        $this->actAsUser(7, array_keys(AccessKitKernel::CAPABILITIES));
        $GLOBALS['__wp_test_serving_rest'] = true;
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/wp-json/access-kit/v1/unmapped';

        $rest = AccessKitKernel::get(WpRestKernel::class);
        self::assertInstanceOf(WpRestKernel::class, $rest);
        $callback = $rest->authorize(KitController::class, 'unmapped', new ConfigurableRestRequest());
        self::assertInstanceOf(WP_Error::class, $callback);
        self::assertSame(['status' => 403, 'error' => 'forbidden'], $callback->get_error_data());
        self::assertSame(403, $rest->handle(KitController::class, 'unmapped', new ConfigurableRestRequest())->get_status());

        // The kernel's own gate on a page request.
        $GLOBALS['__wp_test_serving_rest'] = false;
        $kernel = AccessKitKernel::get(HttpKernelFactory::KERNEL_ID);
        self::assertInstanceOf(HttpKernelInterface::class, $kernel);
        $page = $this->request('GET');
        $page->headers->set('Accept', 'application/json');
        $page->attributes->set('_controller', [KitController::class, 'unmapped']);
        self::assertSame(403, $kernel->handle($page)->getStatusCode());

        self::assertSame([], KitController::$ran);
    }

    protected function request(string $method): Request
    {
        $_SERVER['REQUEST_METHOD'] = $method;
        $_SERVER['REQUEST_URI'] = '/wp-admin/admin.php?page=' . AccessKitKernel::COMPONENT;
        $_GET = ['page' => AccessKitKernel::COMPONENT];

        return $this->factory()->fromGlobals(WpSurface::Admin);
    }
}
