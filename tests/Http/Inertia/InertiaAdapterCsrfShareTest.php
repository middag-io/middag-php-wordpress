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

use Middag\Framework\Http\Attribute\Auth;
use Middag\Framework\Http\Attribute\Csrf;
use Middag\Framework\Http\HttpKernelFactory;
use Middag\Framework\Http\Inertia\InertiaManager;
use Middag\Framework\Http\Security\CsrfTokenShareListener;
use Middag\Framework\Kernel\Container\ControllerLocatorPass;
use Middag\WordPress\Http\Inertia\InertiaAdapter;
use Middag\WordPress\Http\WpRequestFactory;
use Middag\WordPress\Http\WpSurface;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Security\WpNonceVerifier;
use Middag\WordPress\Tests\Runtime\Fixture\AdminKernel;
use PhpToken;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;

require_once __DIR__ . '/../../stubs/wp-request-stubs.php';

/**
 * WP-004, rule 12: in the plugin's booted kernel the page the Inertia adapter
 * renders carries the nonce of the route's token id as the framework's
 * `csrfToken` prop, shared after the gate accepted the request; a refused
 * request hands out no token, and the adapter has no `csrf_token` prop and
 * no nonce action of its own.
 *
 * @internal
 */
#[CoversClass(InertiaAdapter::class)]
final class InertiaAdapterCsrfShareTest extends TestCase
{
    protected function setUp(): void
    {
        WpKernel::resetAll();
        InertiaManager::flush();
        AdminKernel::$change = static function (ContainerBuilder $builder): void {
            $builder->register(InertiaPageController::class, InertiaPageController::class)
                ->setAutowired(true)
                ->addTag(ControllerLocatorPass::TAG);
        };
        $GLOBALS['__wp_test_actions'] = [];
        $GLOBALS['__wp_test_did_action'] = ['init' => 1];
        $GLOBALS['__wp_test_options'] = ['home' => 'https://example.test', 'siteurl' => 'https://example.test'];
        $GLOBALS['__wp_test_logged_in'] = true;
        $GLOBALS['__wp_test_user_id'] = 7;
        $GLOBALS['__wp_test_caps'] = [AdminKernel::CAPABILITIES['things.view'] => true];
    }

    protected function tearDown(): void
    {
        WpKernel::resetAll();
        InertiaManager::flush();
        AdminKernel::$change = null;
        unset($GLOBALS['__wp_test_actions'], $GLOBALS['__wp_test_did_action'], $GLOBALS['__wp_test_options'], $GLOBALS['__wp_test_logged_in'], $GLOBALS['__wp_test_user_id'], $GLOBALS['__wp_test_caps']);
    }

    #[Test]
    public function sharesTheNonceAsCsrfToken(): void
    {
        AdminKernel::init();

        // The page of a route without an id carries the plugin's default token.
        [$response, $request] = $this->visit('page');
        self::assertSame(200, $response->getStatusCode());
        $page = json_decode((string) $response->getContent(), true);
        self::assertIsArray($page);
        self::assertSame('Things/Index', $page['component'] ?? null);
        self::assertSame(wp_create_nonce('admin-fixture:admin_fixture'), $page['props']['csrfToken'] ?? null);
        self::assertSame(wp_create_nonce('admin-fixture:admin_fixture'), $request->attributes->get(CsrfTokenShareListener::REQUEST_ATTRIBUTE));
        self::assertTrue($request->attributes->get(WpNonceVerifier::TOKEN_ISSUED_ATTRIBUTE));

        // A route with its own id shares the nonce of that id.
        WpKernel::resetAll();
        InertiaManager::flush();
        AdminKernel::init();
        [$response] = $this->visit('export');
        $page = json_decode((string) $response->getContent(), true);
        self::assertIsArray($page);
        self::assertSame(wp_create_nonce('admin-fixture:export'), $page['props']['csrfToken'] ?? null);

        // A refused request hands out no token: the share runs after the gate.
        WpKernel::resetAll();
        InertiaManager::flush();
        AdminKernel::init();
        $GLOBALS['__wp_test_caps'] = [];
        [$response, $request] = $this->visit('page');
        self::assertSame(403, $response->getStatusCode());
        self::assertStringNotContainsString(wp_create_nonce('admin-fixture:admin_fixture'), (string) $response->getContent());
        self::assertFalse($request->attributes->has(CsrfTokenShareListener::REQUEST_ATTRIBUTE));
        self::assertFalse($request->attributes->has(WpNonceVerifier::TOKEN_ISSUED_ATTRIBUTE));
        self::assertArrayNotHasKey(CsrfTokenShareListener::PROP, InertiaManager::getShared());
        self::assertSame([], InertiaPageController::$rendered);
    }

    #[Test]
    public function hasNoCsrfTokenProp(): void
    {
        AdminKernel::init();
        [$response] = $this->visit('page');
        $page = json_decode((string) $response->getContent(), true);
        self::assertIsArray($page);
        self::assertArrayHasKey('csrfToken', $page['props'] ?? []);
        self::assertArrayNotHasKey('csrf_token', $page['props'] ?? []);

        // The class has no nonce action and no prop of its own, and calls no nonce function.
        $class = new ReflectionClass(InertiaAdapter::class);
        self::assertFalse($class->hasMethod('nonceAction'));
        self::assertFalse($class->hasMethod('csrfToken'));
        self::assertSame([], $class->getConstants());

        $code = '';

        foreach (PhpToken::tokenize((string) file_get_contents((string) $class->getFileName())) as $token) {
            if (!$token->is([\T_COMMENT, \T_DOC_COMMENT])) {
                $code .= $token->text;
            }
        }

        foreach (['csrf_token', 'csrfToken', 'nonce', 'Nonce', 'SecuritySupport', 'CsrfTokenVerifierInterface'] as $needle) {
            self::assertStringNotContainsString($needle, $code, $needle);
        }
    }

    /**
     * An Inertia visit of an admin page whose controller renders through the
     * adapter, handled by the plugin's kernel.
     *
     * @return array{0: Response, 1: Request}
     */
    private function visit(string $action): array
    {
        InertiaPageController::$rendered = [];
        $kernel = AdminKernel::get(HttpKernelFactory::KERNEL_ID);
        self::assertInstanceOf(HttpKernelInterface::class, $kernel);

        $request = Request::create('https://example.test/wp-admin/admin.php?page=admin-fixture-things', 'GET', server: ['HTTP_X_INERTIA' => 'true', 'HTTP_ACCEPT' => 'application/json']);
        $request->attributes->set(WpRequestFactory::SURFACE_ATTRIBUTE, WpSurface::Admin->value);
        $request->attributes->set('_controller', InertiaPageController::class . '::' . $action);

        return [$kernel->handle($request), $request];
    }
}

/**
 * An admin page that renders through the plugin's Inertia adapter.
 *
 * @internal
 */
final class InertiaPageController
{
    /** @var list<string> */
    public static array $rendered = [];

    public function __construct(private readonly InertiaAdapter $inertia) {}

    #[Auth(capabilities: ['things.view'])]
    public function page(): Response
    {
        self::$rendered[] = 'page';

        return $this->inertia->render('Things/Index', ['title' => 'Things']);
    }

    #[Auth(capabilities: ['things.view'])]
    #[Csrf(id: 'export')]
    public function export(): Response
    {
        self::$rendered[] = 'export';

        return $this->inertia->render('Things/Export');
    }
}
