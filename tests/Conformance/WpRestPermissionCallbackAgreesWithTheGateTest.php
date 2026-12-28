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

use Middag\Framework\Http\Security\AccessOutcome;
use Middag\Framework\Http\Security\AccessRequirementReader;
use Middag\WordPress\Http\WpRequestId;
use Middag\WordPress\Http\WpRestKernel;
use Middag\WordPress\Security\WpNonceVerifier;
use Middag\WordPress\Tests\Http\ConfigurableRestRequest;
use Middag\WordPress\Tests\Runtime\Fixture\AccessKit\KitController;
use Middag\WordPress\Tests\Runtime\Fixture\AccessKitKernel;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use WP_Error;
use WP_REST_Response;

/**
 * WP-008 rules 16 and 18: for every scenario of the kit (caller, method,
 * token, a stateless credential) the REST permission callback answers the
 * mapping of rule 16 applied to `AccessGate::decide()` on the request it
 * converted, and the kernel's access listener, which `handle()` runs on the
 * same request, refuses with the same status and code or runs the action.
 *
 * @internal
 */
final class WpRestPermissionCallbackAgreesWithTheGateTest extends TestCase
{
    use WpAccessKit;

    /** @var array<string, array{0: int, 1: string}> outcome => status and code */
    private const array MAPPING = [
        'LoginRequired' => [401, 'unauthorized'],
        'CapabilityDenied' => [403, 'forbidden'],
        'CsrfRejected' => [403, 'csrf_token_mismatch'],
    ];

    #[Test]
    public function everyKitScenarioGivesTheSameOutcome(): void
    {
        $outcomes = [];

        foreach (['anonymous' => null, 'user' => [], 'granted' => ['known.capability']] as $caller => $keys) {
            foreach (['act', 'unmapped', 'open'] as $action) {
                foreach (['GET', 'POST'] as $method) {
                    foreach ([null, WpNonceVerifier::REST_ACTION, 'access-kit:middag'] as $nonce) {
                        $scenario = sprintf('%s %s %s %s', $caller, $action, $method, $nonce ?? 'no-token');
                        $outcomes[$scenario] = $this->agree($scenario, $keys, $action, $method, $nonce);
                    }
                }
            }
        }

        // Every outcome is reached, so the agreement covers each mapping.
        self::assertSame(['CapabilityDenied', 'CsrfRejected', 'Granted', 'LoginRequired'], $this->sorted($outcomes));
        self::assertSame(AccessOutcome::LoginRequired, $outcomes['anonymous act POST no-token']);
        self::assertSame(AccessOutcome::Granted, $outcomes['anonymous open GET no-token']);
        self::assertSame(AccessOutcome::CsrfRejected, $outcomes['granted act POST access-kit:middag']);
        self::assertSame(AccessOutcome::CapabilityDenied, $outcomes['granted unmapped GET no-token']);
    }

    #[Test]
    public function theWpErrorDataEqualsTheEnvelope(): void
    {
        // Each refusal the permission callback can give, against the envelope
        // the plugin's framework kernel renders for the same request.
        self::assertSame(AccessOutcome::LoginRequired, $this->agree('anonymous write', null, 'act', 'POST', null));
        self::assertSame(AccessOutcome::CapabilityDenied, $this->agree('user without the capability', [], 'act', 'GET', null));
        self::assertSame(AccessOutcome::CsrfRejected, $this->agree('write with a page nonce', ['known.capability'], 'act', 'POST', 'access-kit:middag'));
    }

    #[Test]
    public function aStatelessCredentialGetsTheSameOutcomeFromBoth(): void
    {
        // An application password WordPress validated, no login cookie: the
        // host session storage reports no session, so the CSRF check asks the
        // stateless hook and a write needs no nonce. The capability still
        // applies, and both deciders agree on each case.
        $GLOBALS['__wp_test_app_password'] = 'b2b1c5c0-0000-4000-8000-000000000001';

        try {
            self::assertSame(AccessOutcome::Granted, $this->agree('stateless GET', ['known.capability'], 'act', 'GET', null));
            self::assertSame(AccessOutcome::Granted, $this->agree('stateless POST', ['known.capability'], 'act', 'POST', null));
            self::assertSame(AccessOutcome::CapabilityDenied, $this->agree('stateless without the capability', [], 'act', 'GET', null));
            self::assertSame(AccessOutcome::CapabilityDenied, $this->agree('stateless POST without the capability', [], 'act', 'POST', null));
        } finally {
            unset($GLOBALS['__wp_test_app_password']);
        }
    }

    #[Test]
    public function aStatelessRequestIsGrantedByBoth(): void
    {
        // The same write without the application password is cookie-based and
        // needs the nonce: the credential WordPress validated is what exempts it.
        self::assertSame(AccessOutcome::CsrfRejected, $this->agree('cookie POST', ['known.capability'], 'act', 'POST', null));

        $GLOBALS['__wp_test_app_password'] = 'b2b1c5c0-0000-4000-8000-000000000001';

        try {
            self::assertSame(AccessOutcome::Granted, $this->agree('application password POST', ['known.capability'], 'act', 'POST', null));
            self::assertSame(AccessOutcome::Granted, $this->agree('application password POST, no origin header', ['known.capability'], 'act', 'POST', null, null));
            // The Basic credentials are ambient: a browser header naming
            // another origin is refused before the stateless hook, by both deciders.
            self::assertSame(AccessOutcome::CsrfRejected, $this->agree('application password POST from another origin', ['known.capability'], 'act', 'POST', null, 'https://evil.example'));
        } finally {
            unset($GLOBALS['__wp_test_app_password']);
        }
    }

    /**
     * One scenario on a fresh plugin: the gate's outcome on the converted
     * request, asserted equal to the permission callback's answer and to the
     * listener's answer through `handle()`.
     *
     * @param null|list<string> $keys   null for a caller who is not logged in
     * @param null|string       $origin the `Origin` header, none when null
     */
    private function agree(string $scenario, ?array $keys, string $action, string $method, ?string $nonce, ?string $origin = 'https://example.test'): AccessOutcome
    {
        $this->tearDown();
        $this->setUp();
        KitController::$ran = [];

        if ($keys === null) {
            $this->actAsAnonymous();
        } else {
            $this->actAsUser(7, $keys);
        }

        $GLOBALS['__wp_test_serving_rest'] = true;
        $_SERVER['REQUEST_METHOD'] = $method;

        // WordPress reads an application password from HTTP Basic.
        if (isset($GLOBALS['__wp_test_app_password'])) {
            $_SERVER['PHP_AUTH_USER'] = 'admin';
        } else {
            unset($_SERVER['PHP_AUTH_USER']);
        }

        $_SERVER['REQUEST_URI'] = '/wp-json/access-kit/v1/items';
        $rest = new ConfigurableRestRequest();
        $rest->set_method($method);
        $rest->restHeaders = $origin === null ? [] : ['origin' => [$origin]];

        if ($nonce !== null) {
            $rest->restHeaders['x_wp_nonce'] = [wp_create_nonce($nonce)];
        }

        $kernel = AccessKitKernel::get(WpRestKernel::class);
        self::assertInstanceOf(WpRestKernel::class, $kernel);
        // The reader the REST entry decides with, the kernel's own.
        $reader = (fn (): AccessRequirementReader => $this->reader)->call($kernel);

        $converted = (fn (): Request => $this->convert($rest))->call($kernel);
        $outcome = $this->compiledGate()->decide($reader->forAction(KitController::class, $action), $converted);
        $callback = $kernel->authorize(KitController::class, $action, $rest);
        $listener = $kernel->handle(KitController::class, $action, $rest);

        if ($outcome === AccessOutcome::Granted) {
            self::assertTrue($callback, $scenario);
            self::assertSame(200, $listener->get_status(), $scenario);
            self::assertSame([$action], KitController::$ran, $scenario);

            return $outcome;
        }

        [$status, $code] = self::MAPPING[$outcome->name];
        self::assertInstanceOf(WP_Error::class, $callback, $scenario);
        self::assertSame(['status' => $status, 'error' => $code, 'request' => WpRequestId::current()], $callback->get_error_data(), $scenario);
        self::assertSame($code, $callback->get_error_code(), $scenario);
        self::assertSame($status, $listener->get_status(), $scenario);
        self::assertSame($code, $this->errorOf($listener), $scenario);
        // One vocabulary (WP-007, rule 10): the WP_Error of the permission
        // callback carries the envelope the kernel rendered, not a mapping.
        self::assertSame(['status' => $listener->get_status(), 'error' => $this->errorOf($listener), 'request' => WpRequestId::current()], $callback->get_error_data(), $scenario);
        self::assertSame($this->errorOf($listener), $callback->get_error_code(), $scenario);
        self::assertSame([], KitController::$ran, $scenario);

        return $outcome;
    }

    private function errorOf(WP_REST_Response $response): mixed
    {
        $data = $response->get_data();

        return \is_array($data) ? ($data['error'] ?? null) : null;
    }

    /**
     * @param array<string, AccessOutcome> $outcomes
     *
     * @return list<string>
     */
    private function sorted(array $outcomes): array
    {
        $names = array_values(array_unique(array_map(static fn (AccessOutcome $outcome): string => $outcome->name, $outcomes)));
        sort($names);

        return $names;
    }
}
