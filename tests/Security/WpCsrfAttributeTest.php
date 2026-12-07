<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Security;

use Middag\Framework\Http\Attribute\Auth;
use Middag\Framework\Http\Attribute\Csrf;
use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Http\Security\AccessGate;
use Middag\Framework\Http\Security\AccessOutcome;
use Middag\Framework\Http\Security\AccessRequirementReader;
use Middag\Framework\Http\Security\AccessRequirements;
use Middag\WordPress\Http\Auth\WpAuthenticator;
use Middag\WordPress\Http\WpRequestFactory;
use Middag\WordPress\Http\WpSurface;
use Middag\WordPress\Runtime\WpComponentContext;
use Middag\WordPress\Security\WpCapabilityChecker;
use Middag\WordPress\Security\WpCapabilityMap;
use Middag\WordPress\Security\WpNonceVerifier;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;

require_once __DIR__ . '/../stubs/wp-request-stubs.php';

/**
 * WP-004, rules 4 and 10: `#[Csrf(id: ...)]` makes the route check the nonce
 * of `<componentName>:<id>`, and `#[Csrf(disabled: true)]` opts a route out
 * only in the body of the concrete controller class (on the class, on a
 * method the class itself declares) or on a closure; an opt-out on an
 * ancestor, in a trait or on an inherited method is ignored. Decided by the
 * framework gate over the WordPress ports.
 *
 * @internal
 */
#[CoversClass(WpNonceVerifier::class)]
final class WpCsrfAttributeTest extends TestCase
{
    /** @var array<int, mixed> */
    private array $saved = [];

    protected function setUp(): void
    {
        $this->saved = [$_GET, $_POST, $_COOKIE, $_SERVER];
        $GLOBALS['__wp_test_did_action'] = ['init' => 1];
        $GLOBALS['__wp_test_options'] = ['home' => 'https://example.test', 'siteurl' => 'https://example.test'];
        $GLOBALS['__wp_test_logged_in'] = true;
        $GLOBALS['__wp_test_user_id'] = 7;
        $GLOBALS['__wp_test_caps'] = ['acme_items_edit' => true];
        $_GET = [];
        $_COOKIE = [];
    }

    protected function tearDown(): void
    {
        [$_GET, $_POST, $_COOKIE, $_SERVER] = $this->saved;
        unset($GLOBALS['__wp_test_did_action'], $GLOBALS['__wp_test_options'], $GLOBALS['__wp_test_logged_in'], $GLOBALS['__wp_test_user_id'], $GLOBALS['__wp_test_caps'], $GLOBALS['__wp_test_serving_rest']);
    }

    #[Test]
    public function csrfIdIsTheNonceAction(): void
    {
        $reader = $this->reader();
        $destroy = $reader->forAction(CsrfIdController::class, 'destroy');
        $store = $reader->forAction(CsrfIdController::class, 'store');

        self::assertSame('delete_order', $destroy->csrfTokenId);
        self::assertFalse($destroy->csrfExempt);
        // The default id is the plugin's own (WP-004, rule 4).
        self::assertSame('acme_shop', $store->csrfTokenId);

        foreach ([WpSurface::Admin, WpSurface::Front] as $surface) {
            // The route's id is the nonce action, under the component.
            self::assertSame(AccessOutcome::Granted, $this->decide($destroy, $surface, wp_create_nonce('acme-shop:delete_order')), $surface->value);
            self::assertSame(AccessOutcome::CsrfRejected, $this->decide($destroy, $surface, wp_create_nonce('acme-shop:acme_shop')), $surface->value . ': the default token');
            self::assertSame(AccessOutcome::CsrfRejected, $this->decide($destroy, $surface, wp_create_nonce('delete_order')), $surface->value . ': the bare id');
            self::assertSame(AccessOutcome::CsrfRejected, $this->decide($destroy, $surface, wp_create_nonce('other-plugin:delete_order')), $surface->value . ': another plugin');
            self::assertSame(AccessOutcome::CsrfRejected, $this->decide($destroy, $surface, null), $surface->value . ': no token');

            // A route without an id checks the plugin's default.
            self::assertSame(AccessOutcome::Granted, $this->decide($store, $surface, wp_create_nonce('acme-shop:acme_shop')), $surface->value);
            self::assertSame(AccessOutcome::CsrfRejected, $this->decide($store, $surface, wp_create_nonce('acme-shop:delete_order')), $surface->value);
        }

        // On REST the action is wp_rest whatever id the route declares (rule 5).
        self::assertSame(AccessOutcome::Granted, $this->decide($destroy, WpSurface::Rest, wp_create_nonce('wp_rest')));
        self::assertSame(AccessOutcome::CsrfRejected, $this->decide($destroy, WpSurface::Rest, wp_create_nonce('acme-shop:delete_order')));

        // The token the plugin hands out for the route is that nonce.
        $verifier = new WpNonceVerifier(new WpComponentContext('acme-shop', '1.0.0'), new WpAuthenticator(new NullLogger()));
        self::assertSame(wp_create_nonce('acme-shop:delete_order'), $verifier->getToken($this->request(WpSurface::Admin, null), $destroy->csrfTokenId));
    }

    #[Test]
    public function disabledCountsOnlyInTheConcreteBody(): void
    {
        $reader = $this->reader();

        $cases = [
            'on a method the concrete class declares' => [[ConcreteMethodOptOutController::class, 'hook'], true],
            'on the concrete class' => [[ConcreteClassOptOutController::class, 'hook'], true],
            'on a closure' => [#[Auth(capabilities: ['items.edit'])] #[Csrf(disabled: true)] static fn (): null => null, true],
            'on an ancestor class' => [[AncestorClassOptOutController::class, 'hook'], false],
            'on an inherited method' => [[InheritedMethodOptOutController::class, 'hook'], false],
            'on the ancestor method the concrete class overrides' => [[OverridingMethodController::class, 'hook'], false],
            'on a trait method' => [[TraitOptOutController::class, 'hook'], false],
            'nowhere' => [[ConcreteMethodOptOutController::class, 'store'], false],
        ];

        foreach ($cases as $case => [$controller, $exempt]) {
            $requirements = $reader->forCallable($controller);
            self::assertSame($exempt, $requirements->csrfExempt, $case);

            foreach ([WpSurface::Admin, WpSurface::Front, WpSurface::Rest] as $surface) {
                // A POST with no token and from another origin.
                $outcome = $this->decide($requirements, $surface, null, 'https://evil.example.test');
                self::assertSame($exempt ? AccessOutcome::Granted : AccessOutcome::CsrfRejected, $outcome, $case . ' on ' . $surface->value);
            }

            // The opt-out drops the CSRF step only: login and capability still apply.
            $GLOBALS['__wp_test_caps'] = [];
            self::assertSame(AccessOutcome::CapabilityDenied, $this->decide($requirements, WpSurface::Admin, null), $case);
            $GLOBALS['__wp_test_caps'] = ['acme_items_edit' => true];
        }
    }

    private function reader(): AccessRequirementReader
    {
        return new AccessRequirementReader(new WpComponentContext('acme-shop', '1.0.0'));
    }

    /**
     * The gate over the WordPress ports, as the bootstrap binds them, on a
     * POST of the surface carrying `$nonce` in `_wpnonce`.
     */
    private function decide(AccessRequirements $requirements, WpSurface $surface, ?string $nonce, string $origin = 'https://example.test'): AccessOutcome
    {
        $authenticator = new WpAuthenticator(new NullLogger());
        $gate = new AccessGate(
            $authenticator,
            new WpCapabilityChecker(new WpCapabilityMap(['items.edit' => 'acme_items_edit'], ['acme_items_edit']), new NullLogger()),
            AccessDefault::RequireLogin,
            null,
            new WpNonceVerifier(new WpComponentContext('acme-shop', '1.0.0'), $authenticator),
        );

        return $gate->decide($requirements, $this->request($surface, $nonce, $origin));
    }

    private function request(WpSurface $surface, ?string $nonce, string $origin = 'https://example.test'): Request
    {
        $GLOBALS['__wp_test_serving_rest'] = $surface === WpSurface::Rest;
        $_POST = $nonce === null ? [] : ['_wpnonce' => $nonce];
        $_SERVER = ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => $surface === WpSurface::Rest ? '/wp-json/acme/v1/orders' : '/orders', 'HTTP_ORIGIN' => $origin];

        return (new WpRequestFactory())->fromGlobals($surface);
    }
}

/**
 * @internal
 */
final class CsrfIdController
{
    #[Auth(capabilities: ['items.edit'])]
    #[Csrf(id: 'delete_order')]
    public function destroy(): void {}

    #[Auth(capabilities: ['items.edit'])]
    public function store(): void {}
}

/**
 * @internal
 */
final class ConcreteMethodOptOutController
{
    #[Auth(capabilities: ['items.edit'])]
    #[Csrf(disabled: true)]
    public function hook(): void {}

    #[Auth(capabilities: ['items.edit'])]
    public function store(): void {}
}

/**
 * @internal
 */
#[Csrf(disabled: true)]
final class ConcreteClassOptOutController
{
    #[Auth(capabilities: ['items.edit'])]
    public function hook(): void {}
}

/**
 * @internal
 */
#[Csrf(disabled: true)]
abstract class OptOutAncestorController
{
    #[Auth(capabilities: ['items.edit'])]
    public function hook(): void {}
}

/**
 * @internal
 */
final class AncestorClassOptOutController extends OptOutAncestorController {}

/**
 * @internal
 */
abstract class OptOutMethodAncestorController
{
    #[Auth(capabilities: ['items.edit'])]
    #[Csrf(disabled: true)]
    public function hook(): void {}
}

/**
 * @internal
 */
final class InheritedMethodOptOutController extends OptOutMethodAncestorController {}

/**
 * @internal
 */
final class OverridingMethodController extends OptOutMethodAncestorController
{
    #[Auth(capabilities: ['items.edit'])]
    public function hook(): void {}
}

/**
 * @internal
 */
trait OptOutTrait
{
    #[Auth(capabilities: ['items.edit'])]
    #[Csrf(disabled: true)]
    public function hook(): void {}
}

/**
 * @internal
 */
final class TraitOptOutController
{
    use OptOutTrait;
}
