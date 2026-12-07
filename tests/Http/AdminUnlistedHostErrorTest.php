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

use Closure;
use Middag\Framework\Kernel\Container\HostVisibilityPass;
use Middag\WordPress\Admin\AdminRouteRegistrar;
use Middag\WordPress\Admin\MenuPage;
use Middag\WordPress\Http\Routing\PublicRouteRegistrar;
use Middag\WordPress\Tests\Http\Routing\FrontEntryTestCase;
use Middag\WordPress\Tests\Integration\Http\Fixture\RecordingLogger;
use Middag\WordPress\Tests\Runtime\Fixture\Front\OrdersController;
use Middag\WordPress\Tests\Runtime\Fixture\FrontKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use WP_Error;

/**
 * WP-008 rule 7: an authentication error that WordPress recorded with a code
 * outside the closed list is an unknown host state. On an admin or a front
 * request the entry answers the kernel's 500 and logs it at `critical`; the
 * gate never reads it as "not authenticated". A code of the list is the 401
 * of a caller who is not logged in.
 *
 * @internal
 */
#[CoversClass(AdminRouteRegistrar::class)]
#[CoversClass(PublicRouteRegistrar::class)]
final class AdminUnlistedHostErrorTest extends FrontEntryTestCase
{
    private const string LOGGER_ID = 'test.host_error_logger';

    protected function setUp(): void
    {
        parent::setUp();

        $emitters = FrontKernel::$change;
        self::assertInstanceOf(Closure::class, $emitters);
        FrontKernel::$change = static function (ContainerBuilder $builder) use ($emitters): void {
            $emitters($builder);
            $builder->register(self::LOGGER_ID, RecordingLogger::class)->addTag(HostVisibilityPass::HOST_ENTRY_TAG);
            $builder->setAlias(LoggerInterface::class, self::LOGGER_ID);
        };
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['wp_rest_application_password_status'], $GLOBALS['pagenow']);
        parent::tearDown();
    }

    #[Test]
    public function anUnlistedHostErrorCodeIs500(): void
    {
        $this->logIn('orders.view');
        $GLOBALS['wp_rest_application_password_status'] = new WP_Error('acme_token_revoked', 'Revoked.');

        self::assertSame([500, 1], $this->admin());
        self::assertSame([500, 1], $this->front());
        self::assertSame([], OrdersController::$ran);

        // A code of the closed list: not authenticated, never a failure.
        $GLOBALS['wp_rest_application_password_status'] = new WP_Error('incorrect_password', 'No.');

        self::assertSame([401, 0], $this->admin());
        self::assertSame([401, 0], $this->front());
        self::assertSame([], OrdersController::$ran);
    }

    /**
     * An admin request of a page of the plugin, on a fresh boot: the status
     * and the number of `critical` records.
     *
     * @return array{0: null|int, 1: int}
     */
    private function admin(): array
    {
        $this->resetPlugin();
        $this->boot();

        $admin = FrontKernel::get(AdminRouteRegistrar::class);
        self::assertInstanceOf(AdminRouteRegistrar::class, $admin);
        $admin->register(new MenuPage('Front', 'Front', 'orders.view', routeBase: '/area'), []);

        $GLOBALS['pagenow'] = 'admin.php';
        $_GET = ['page' => FrontKernel::COMPONENT];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/wp-admin/admin.php?page=' . FrontKernel::COMPONENT;
        $_SERVER['HTTP_ACCEPT'] = 'application/json';

        $emitter = FrontKernel::get(self::ADMIN_EMITTER_ID);
        self::assertInstanceOf(RecordingEmitter::class, $emitter);

        try {
            $emitter->capture(static function () use ($admin): void {
                $admin->handleEarlyRequest();
            });
        } catch (TerminateSignal) {
            // The entry ends the request.
        }

        return [$emitter->status, $this->criticals()];
    }

    /**
     * A front request of a route of the plugin, on a fresh boot.
     *
     * @return array{0: null|int, 1: int}
     */
    private function front(): array
    {
        $this->resetPlugin();
        $this->boot();
        $this->request('/orders/42', 'GET', [], [], ['HTTP_ACCEPT' => 'application/json']);
        $this->templateRedirect();

        return [$this->emitter()->status, $this->criticals()];
    }

    private function criticals(): int
    {
        $logger = FrontKernel::get(self::LOGGER_ID);
        self::assertInstanceOf(RecordingLogger::class, $logger);

        return \count(array_filter($logger->records, static fn (array $record): bool => $record['level'] === 'critical' && str_contains($record['message'], 'host state')));
    }
}
