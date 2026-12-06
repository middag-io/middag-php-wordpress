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
use WP_REST_Request;
use WP_REST_Server;
use WP_User;

/**
 * WP-008, rules 4, 5 and 19, on a real WordPress: the two registrars give the
 * same answer for each of the four declarations (no `#[Auth]`,
 * `login: false`, a capability, `login: true`), for an anonymous caller, a
 * logged-in user without the capability and one with it.
 *
 * The REST kernel is built by hand over the WordPress ports: a product
 * compile refuses the login-only declarations (`WpAccessPass`), and the
 * matrix shows what the gate answers if one is reached anyway. Its HTTP
 * kernel is a double that answers 200, so a 200 means the route ran.
 *
 * @internal
 */
#[CoversClass(WpRestKernel::class)]
#[CoversClass(RestRouteRegistrar::class)]
#[CoversClass(RestRouteAttributeRegistrar::class)]
final class RestAccessMatrixTest extends TestCase
{
    /** declaration => [nobody, subscriber, capable] */
    private const array EXPECTED = [
        'undeclared' => [401, 200, 200],
        'open' => [200, 200, 200],
        'capability' => [401, 403, 200],
        'login' => [401, 200, 200],
    ];

    private static int $subscriber = 0;

    private static int $capable = 0;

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
        $context = new WpComponentContext('matrix', '1.0.0');
        $attribute = new RestRouteAttributeRegistrar($kernel, $context, new ServiceLocator([MatrixAttributeController::class => static fn (): MatrixAttributeController => new MatrixAttributeController()]), apiVersion: 'attribute');
        $attribute->addController(MatrixAttributeController::class);

        $listed = new RestRouteRegistrar(new ServiceLocator([MatrixListedController::class => static fn (): MatrixListedController => new MatrixListedController()]), $kernel, $context, 'listed');
        $listed->addController(MatrixListedController::class);

        $GLOBALS['wp_rest_server'] = null;
        add_action('rest_api_init', $attribute->register(...));
        add_action('rest_api_init', $listed->register(...));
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
                foreach ([0, self::$subscriber, self::$capable] as $user) {
                    wp_set_current_user($user);
                    $answers[$registrar][$declaration][] = rest_do_request(new WP_REST_Request('GET', '/matrix/' . $registrar . '/' . $declaration))->get_status();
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
            $response = rest_do_request(new WP_REST_Request('GET', '/matrix/' . $registrar . '/undeclared'));

            self::assertSame(401, $response->get_status(), $registrar);
            self::assertSame('unauthorized', $response->get_data()['code'] ?? null, $registrar);
        }
    }
}

/**
 * @internal
 */
final class MatrixAttributeController
{
    #[Route('/undeclared', methods: ['GET'])]
    public function undeclared(): void {}

    #[Route('/open', methods: ['GET'])]
    #[Auth(login: false)]
    public function open(): void {}

    #[Route('/capability', methods: ['GET'])]
    #[Auth(capabilities: ['items.view'])]
    public function capability(): void {}

    #[Route('/login', methods: ['GET'])]
    #[Auth(login: true)]
    public function login(): void {}
}

/**
 * @internal
 */
final class MatrixListedController implements RestControllerInterface
{
    public function routes(): array
    {
        return array_map(static fn (string $action): RestRoute => new RestRoute('/' . $action, 'GET', $action), ['undeclared', 'open', 'capability', 'login']);
    }

    public function undeclared(): void {}

    #[Auth(login: false)]
    public function open(): void {}

    #[Auth(capabilities: ['items.view'])]
    public function capability(): void {}

    #[Auth(login: true)]
    public function login(): void {}
}
