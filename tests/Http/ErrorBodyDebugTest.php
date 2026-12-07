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

use Middag\WordPress\Http\Routing\PublicRouteRegistrar;
use Middag\WordPress\Http\WpExceptionRenderer;
use Middag\WordPress\Tests\Http\Routing\FrontEntryTestCase;
use Middag\WordPress\Tests\Runtime\Fixture\Front\ApiErrorController;
use Middag\WordPress\Tests\Runtime\Fixture\Front\OrdersController;
use Middag\WordPress\Tests\Runtime\Fixture\FrontKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Test;

/**
 * WP-007 and WP-009 rule 3, through a real plugin kernel on a site with
 * `WP_DEBUG` and `WP_DEBUG_DISPLAY` on: the `debug` member reaches a 5xx
 * body only; a 4xx of the same site never carries it.
 *
 * @internal
 */
#[CoversClass(WpExceptionRenderer::class)]
final class ErrorBodyDebugTest extends FrontEntryTestCase
{
    #[Test]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function debugToTheLogShowsNoDetailInAnyResponse(): void
    {
        // WP_DEBUG on, display off: the usual "debug to the log" site, often in
        // production. kernel.debug follows WP_DEBUG (the log level); nothing a
        // response shows does.
        \define('WP_DEBUG', true);
        \define('WP_DEBUG_DISPLAY', false);
        ini_set('error_log', (string) tempnam(sys_get_temp_dir(), 'ebd'));
        $this->routes();

        $this->boot();
        $this->request('/api-failing', server: ['HTTP_ACCEPT' => 'application/json']);
        $this->templateRedirect();
        $api = json_decode($this->emitter()->body, true);

        self::assertSame(500, $this->emitter()->status);
        self::assertSame(['success' => false, 'error' => 'server_error', 'message' => 'The order store failed.'], $api, "the controller's debug payload is dropped");
        self::assertStringNotContainsString('SQLSTATE', $this->emitter()->body);

        $this->resetPlugin();
        $this->boot();
        $this->request('/explode', server: ['HTTP_ACCEPT' => 'application/json']);
        $this->templateRedirect();

        self::assertSame(['success' => false, 'error' => 'server_error', 'message' => 'Server Error'], json_decode($this->emitter()->body, true), 'the rendered 5xx stays generic');
    }

    #[Test]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function aControllerDebugPayloadLeavesOnlyWithTheDisplayOn(): void
    {
        \define('WP_DEBUG', true);
        \define('WP_DEBUG_DISPLAY', true);
        ini_set('error_log', (string) tempnam(sys_get_temp_dir(), 'ebd'));
        $this->routes();

        $this->boot();
        $this->request('/api-failing', server: ['HTTP_ACCEPT' => 'application/json']);
        $this->templateRedirect();
        $api = json_decode($this->emitter()->body, true);

        self::assertIsArray($api);
        self::assertSame(['detail' => ApiErrorController::DETAIL], $api['debug'] ?? null);
    }

    #[Test]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function onlyA5xxBodyCarriesDebug(): void
    {
        \define('WP_DEBUG', true);
        \define('WP_DEBUG_DISPLAY', true);
        // The log lines of the failures go to a file, not to the child's stderr.
        ini_set('error_log', (string) tempnam(sys_get_temp_dir(), 'ebd'));
        $this->routes();

        $this->boot();
        $this->request('/explode', server: ['HTTP_ACCEPT' => 'application/json']);
        $this->templateRedirect();
        $server = json_decode($this->emitter()->body, true);

        self::assertSame(500, $this->emitter()->status);
        self::assertIsArray($server);
        self::assertSame('The order store is down.', $server['debug']['message'] ?? null, 'the display is on: a 5xx carries the detail');

        $this->resetPlugin();
        $this->boot();
        // The order page needs a capability the anonymous visitor lacks.
        $this->request('/orders/7', server: ['HTTP_ACCEPT' => 'application/json']);
        $this->templateRedirect();
        $client = json_decode($this->emitter()->body, true);

        self::assertGreaterThanOrEqual(400, $this->emitter()->status);
        self::assertLessThan(500, $this->emitter()->status);
        self::assertIsArray($client);
        self::assertArrayNotHasKey('debug', $client, 'a 4xx never carries the detail');
    }

    private function routes(): void
    {
        FrontKernel::$routes = static function (PublicRouteRegistrar $public): void {
            FrontKernel::addRoutes($public);
            $public->addRoute('explode', '/explode', OrdersController::class, 'explode', [], ['GET']);
            $public->addRoute('api_failing', '/api-failing', ApiErrorController::class, 'failing', [], ['GET']);
        };
    }
}
