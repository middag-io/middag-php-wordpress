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

use Middag\Framework\Http\Attribute\Auth;
use Middag\Framework\Http\HttpKernelFactory;
use Middag\WordPress\Http\WpRequestFactory;
use Middag\WordPress\Http\WpRestKernel;
use Middag\WordPress\Http\WpSurface;
use Middag\WordPress\Tests\Admin\AdminEntryTestCase;
use Middag\WordPress\Tests\Runtime\Fixture\Admin\ThingsController;
use Middag\WordPress\Tests\Runtime\Fixture\AdminKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use WP_Error;

/**
 * WP-004 rule 9 and WP-008 rule 15: a failed token check is a 403 with
 * `csrf_token_mismatch` on every surface and format, never a 419. The REST
 * answer on a real WordPress is proved by
 * `Integration\Http\WpRestKernelAuthorizeTest::csrfRejectedIs403CsrfTokenMismatch`.
 *
 * @internal
 */
#[CoversClass(WpRestKernel::class)]
final class CsrfFailureRendersForbiddenTest extends AdminEntryTestCase
{
    #[Test]
    public function everySurfaceAnswers403CsrfTokenMismatch(): void
    {
        $this->grant('things.view');
        $GLOBALS['__wp_test_caps']['acme_items_edit'] = true;

        // Admin page, a browser form and an XHR, without the nonce.
        foreach ([[], ['HTTP_ACCEPT' => 'application/json', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']] as $server) {
            $this->reboot();
            $this->request('admin.php', ['page' => 'admin-fixture-things', 'route' => '/things'], 'POST', ['name' => 'x'], ['HTTP_ORIGIN' => 'https://example.test', ...$server]);
            $this->adminInit();

            self::assertSame(403, $this->emitter()->status);

            if ($server !== []) {
                self::assertSame('csrf_token_mismatch', json_decode($this->emitter()->body, true)['error'] ?? null);
            }
        }

        // Front: the kernel's gate on a POST without a token.
        $kernel = AdminKernel::get(HttpKernelFactory::KERNEL_ID);
        self::assertInstanceOf(HttpKernelInterface::class, $kernel);
        $front = Request::create('https://example.test/things', 'POST', ['name' => 'x'], server: ['HTTP_ACCEPT' => 'application/json', 'HTTP_ORIGIN' => 'https://example.test']);
        $front->attributes->set(WpRequestFactory::SURFACE_ATTRIBUTE, WpSurface::Front->value);

        $response = $kernel->handle($front);
        self::assertSame(403, $response->getStatusCode());
        self::assertSame('csrf_token_mismatch', json_decode((string) $response->getContent(), true)['error'] ?? null);

        // REST: the permission callback.
        $request = new ConfigurableRestRequest();
        $request->set_method('POST');

        $rest = RestKernelHarness::kernel()->authorize(CsrfRestController::class, 'store', $request);
        self::assertInstanceOf(WP_Error::class, $rest);
        self::assertSame('csrf_token_mismatch', $rest->get_error_code());
        self::assertSame(['status' => 403, 'error' => 'csrf_token_mismatch'], $rest->get_error_data());

        self::assertSame([], ThingsController::$ran);
    }
}

/**
 * @internal
 */
final class CsrfRestController
{
    #[Auth(capabilities: ['items.edit'])]
    public function store(): void {}
}
