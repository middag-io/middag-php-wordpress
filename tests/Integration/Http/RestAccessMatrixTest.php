<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Http;

use LogicException;
use Middag\Framework\Http\Attribute\Auth;
use Middag\WordPress\Http\Contract\RestControllerInterface;
use Middag\WordPress\Http\Routing\RestRoute;
use Middag\WordPress\Http\Routing\RestRouteAttributeRegistrar;
use Middag\WordPress\Http\Routing\RestRouteRegistrar;
use Middag\WordPress\Http\WpRestKernel;
use Middag\WordPress\Runtime\WpComponentContext;
use Middag\WordPress\Tests\Http\RestKernelHarness;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Routing\Attribute\Route;
use WP_Error;
use WP_REST_Request;
use WP_REST_Server;
use WP_User;

/**
 * WP-008, rules 4, 5 and 19, on a real WordPress: the two registrars give the
 * same answer for each of the four declarations (no `#[Auth]`,
 * `login: false`, a capability, `login: true`), for an anonymous caller, a
 * logged-in user without the capability and one with it.
 *
 * The REST kernel is built by hand over the WordPress ports, so no compile
 * pass runs: the two login-only declarations (no `#[Auth]`, `login: true`)
 * are refused by `WpRestKernel::registerRoute()` itself on both registrars,
 * and the matrix shows what the permission callback would answer if one were
 * reached anyway, the reason for the refusal. Its HTTP kernel is a double
 * that answers 200, so a 200 means the route ran.
 *
 * @internal
 */
#[CoversClass(WpRestKernel::class)]
#[CoversClass(RestRouteRegistrar::class)]
#[CoversClass(RestRouteAttributeRegistrar::class)]
final class RestAccessMatrixTest extends TestCase
{
    /** declaration => [registered, [nobody, subscriber, capable]] */
    private const array EXPECTED = [
        'undeclared' => [false, [401, 200, 200]],
        'open' => [true, [200, 200, 200]],
        'capability' => [true, [401, 403, 200]],
        'login' => [false, [401, 200, 200]],
    ];

    private const array ATTRIBUTE = [
        'undeclared' => MatrixAttributeUndeclared::class,
        'open' => MatrixAttributeOpen::class,
        'capability' => MatrixAttributeCapability::class,
        'login' => MatrixAttributeLogin::class,
    ];

    private static int $subscriber = 0;

    private static int $capable = 0;

    private static WpRestKernel $kernel;

    /** @var array<string, array<string, string>> registrar => declaration => the refusal of the registration */
    private static array $refused = [];

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        foreach (['subscriber', 'capable'] as $name) {
            $id = wp_insert_user(['user_login' => 'matrix_' . $name, 'user_pass' => wp_generate_password(), 'user_email' => $name . '@matrix.example.org', 'role' => 'subscriber']);
            self::assertIsInt($id);
            self::${$name} = $id;
        }

        $capable = get_user_by('id', self::$capable);
        self::assertInstanceOf(WP_User::class, $capable);
        $capable->add_cap(RestKernelHarness::CAPABILITIES['items.view']);
        $kernel = RestKernelHarness::kernel();
        self::$kernel = $kernel;
        $context = new WpComponentContext('matrix', '1.0.0');
        self::$refused = [];

        $GLOBALS['wp_rest_server'] = null;
        add_action('rest_api_init', static function () use ($kernel, $context): void {
            foreach (self::ATTRIBUTE as $declaration => $class) {
                $attribute = new RestRouteAttributeRegistrar($kernel, $context, new ServiceLocator([$class => static fn (): object => new $class()]), apiVersion: 'attribute');
                $attribute->addController($class);
                self::registerOrRecord('attribute', $declaration, $attribute->register(...));

                $listed = new RestRouteRegistrar(new ServiceLocator([MatrixListedController::class => static fn (): MatrixListedController => new MatrixListedController($declaration)]), $kernel, $context, 'listed');
                $listed->addController(MatrixListedController::class);
                self::registerOrRecord('listed', $declaration, $listed->register(...));
            }
        });
        self::assertInstanceOf(WP_REST_Server::class, rest_get_server());
    }

    public static function tearDownAfterClass(): void
    {
        require_once ABSPATH . 'wp-admin/includes/user.php';
        wp_delete_user(self::$subscriber);
        wp_delete_user(self::$capable);
        wp_set_current_user(0);
        $GLOBALS['wp_rest_server'] = null;
        remove_all_actions('rest_api_init');
        parent::tearDownAfterClass();
    }

    #[Test]
    public function bothRegistrarsGiveTheSameAnswerForEachDeclaration(): void
    {
        $answers = [];

        foreach (['attribute', 'listed'] as $registrar) {
            foreach (array_keys(self::EXPECTED) as $declaration) {
                $registered = !isset(self::$refused[$registrar][$declaration]);
                $statuses = [];

                foreach ([0, self::$subscriber, self::$capable] as $user) {
                    wp_set_current_user($user);
                    $request = new WP_REST_Request('GET', '/matrix/' . $registrar . '/' . $declaration);
                    $statuses[] = $registered ? rest_do_request($request)->get_status() : $this->permission($registrar, $declaration, $request);
                }

                $answers[$registrar][$declaration] = [$registered, $statuses];

                if (!$registered) {
                    self::assertSame(404, rest_do_request(new WP_REST_Request('GET', '/matrix/' . $registrar . '/' . $declaration))->get_status());
                    self::assertStringContainsString('declares no capability', self::$refused[$registrar][$declaration]);
                }
            }
        }

        wp_set_current_user(0);

        self::assertSame(self::EXPECTED, $answers['attribute']);
        self::assertSame(self::EXPECTED, $answers['listed']);
    }

    #[Test]
    public function anAnonymousCallerOfARouteWithoutAuthGets401(): void
    {
        wp_set_current_user(0);

        foreach (['attribute', 'listed'] as $registrar) {
            $result = $this->permissionCallback($registrar, 'undeclared', new WP_REST_Request('GET', '/matrix/' . $registrar . '/undeclared'));

            self::assertInstanceOf(WP_Error::class, $result, $registrar);
            self::assertSame(401, $result->get_error_data()['status'] ?? null, $registrar);
            self::assertSame('unauthorized', $result->get_error_code(), $registrar);
        }
    }

    private static function registerOrRecord(string $registrar, string $declaration, callable $register): void
    {
        try {
            $register();
        } catch (LogicException $logicException) {
            self::$refused[$registrar][$declaration] = $logicException->getMessage();
        }
    }

    /**
     * The status the permission callback of a declaration answers.
     */
    private function permission(string $registrar, string $declaration, WP_REST_Request $request): int
    {
        $result = $this->permissionCallback($registrar, $declaration, $request);

        return $result instanceof WP_Error ? (int) ($result->get_error_data()['status'] ?? 0) : 200;
    }

    private function permissionCallback(string $registrar, string $declaration, WP_REST_Request $request): true|WP_Error
    {
        return $registrar === 'attribute'
            ? self::$kernel->authorize(self::ATTRIBUTE[$declaration], 'action', $request)
            : self::$kernel->authorize(MatrixListedController::class, $declaration, $request);
    }
}

/**
 * @internal
 */
final class MatrixAttributeUndeclared
{
    #[Route('/undeclared', methods: ['GET'])]
    public function action(): void {}
}

/**
 * @internal
 */
final class MatrixAttributeOpen
{
    #[Route('/open', methods: ['GET'])]
    #[Auth(login: false)]
    public function action(): void {}
}

/**
 * @internal
 */
final class MatrixAttributeCapability
{
    #[Route('/capability', methods: ['GET'])]
    #[Auth(capabilities: ['items.view'])]
    public function action(): void {}
}

/**
 * @internal
 */
final class MatrixAttributeLogin
{
    #[Route('/login', methods: ['GET'])]
    #[Auth(login: true)]
    public function action(): void {}
}

/**
 * Lists the route of one declaration.
 *
 * @internal
 */
final readonly class MatrixListedController implements RestControllerInterface
{
    public function __construct(private string $declaration = 'open') {}

    public function routes(): array
    {
        return [new RestRoute('/' . $this->declaration, 'GET', $this->declaration)];
    }

    public function undeclared(): void {}

    #[Auth(login: false)]
    public function open(): void {}

    #[Auth(capabilities: ['items.view'])]
    public function capability(): void {}

    #[Auth(login: true)]
    public function login(): void {}
}
