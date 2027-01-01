<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Conformance;

use LogicException;
use Middag\Framework\Http\Auth\CapabilityReference;
use Middag\Framework\Http\Auth\CapabilityRequirement;
use Middag\Framework\Http\Contract\AuthenticatorInterface;
use Middag\Framework\Http\Contract\CapabilityCheckerInterface;
use Middag\Framework\Http\HttpKernelFactory;
use Middag\Framework\Http\Security\AbstractCsrfTokenVerifier;
use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Http\Security\AccessGate;
use Middag\Framework\Http\Security\CsrfTokenVerifierInterface;
use Middag\WordPress\Http\Auth\WpAuthenticator;
use Middag\WordPress\Http\WpRequestFactory;
use Middag\WordPress\Runtime\WpComponentContext;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Security\WpNonceVerifier;
use Middag\WordPress\Tests\Runtime\Fixture\AccessKitKernel;
use WP_Session_Tokens;

require_once __DIR__ . '/../stubs/wp-request-stubs.php';

/**
 * The WordPress ports of the framework's access kit: the gate the fixture
 * plugin's container compiles, its authenticator, checker and verifier, and
 * the WordPress state the kit's callers stand for. A class that uses it
 * supplies `request()`.
 *
 * @internal
 */
trait WpAccessKit
{
    protected function setUp(): void
    {
        WpKernel::resetAll();
        $GLOBALS['__wp_test_did_action'] = ['init' => 1];
        $GLOBALS['__wp_test_options'] = ['home' => 'https://example.test', 'siteurl' => 'https://example.test'];
        $GLOBALS['__wp_test_actions'] = [];
        $this->actAsAnonymous();
        AccessKitKernel::init();
    }

    protected function tearDown(): void
    {
        WpKernel::resetAll();
        $_SERVER['REQUEST_METHOD'] = 'GET';
        unset(
            $GLOBALS['__wp_test_did_action'],
            $GLOBALS['__wp_test_options'],
            $GLOBALS['__wp_test_logged_in'],
            $GLOBALS['__wp_test_user_id'],
            $GLOBALS['__wp_test_caps'],
            $GLOBALS['__wp_test_serving_rest'],
            $GLOBALS['__wp_test_session_token'],
            $GLOBALS['__wp_test_sessions'],
            $_SERVER['HTTP_X_WP_NONCE'],
            $_SERVER['HTTP_ORIGIN'],
        );
        $_GET = [];
        $_POST = [];
    }

    /**
     * The compiled gate for the plugin's own ports; a gate over other
     * ports is built with the compiled verifier and the default the kit
     * requires.
     */
    protected function createGate(?AuthenticatorInterface $authenticator = null, ?CapabilityCheckerInterface $capabilities = null): AccessGate
    {
        $compiled = $this->compiledGate();

        if ($authenticator === $this->authenticator() && $capabilities === $this->capabilityChecker()) {
            return $compiled;
        }

        return new AccessGate($authenticator, $capabilities, $authenticator instanceof AuthenticatorInterface ? AccessDefault::RequireLogin : AccessDefault::Public, null, $this->port($compiled, 'csrf', CsrfTokenVerifierInterface::class));
    }

    protected function authenticator(): AuthenticatorInterface
    {
        return $this->port($this->compiledGate(), 'authenticator', AuthenticatorInterface::class);
    }

    protected function capabilityChecker(): CapabilityCheckerInterface
    {
        return $this->port($this->compiledGate(), 'capabilities', CapabilityCheckerInterface::class);
    }

    protected function actAsAnonymous(): void
    {
        $GLOBALS['__wp_test_logged_in'] = false;
        $GLOBALS['__wp_test_user_id'] = 0;
        $GLOBALS['__wp_test_caps'] = [];
    }

    /**
     * A WordPress user id is an integer (WP-008, rule 7): the kit proves the
     * integer path with a large id instead of a string one.
     */
    protected function supportsStringIds(): bool
    {
        return false;
    }

    /**
     * A WordPress user: logged in, granted the mapped capability of each key.
     * A WordPress user id is an integer (`id(): ?int`, WP-008 rule 7), so a
     * string id cannot be acted as.
     *
     * @param list<string> $grantedKeys
     */
    protected function actAsUser(int|string $id, array $grantedKeys = []): void
    {
        if (!\is_int($id)) {
            // supportsStringIds() is false, so the kit never asks for one.
            throw new LogicException('A WordPress user id is an integer; WpAuthenticator::id() is ?int (WP-008, rule 7).');
        }

        $GLOBALS['__wp_test_logged_in'] = true;
        $GLOBALS['__wp_test_user_id'] = $id;
        $GLOBALS['__wp_test_caps'] = [];

        foreach ($grantedKeys as $key) {
            $GLOBALS['__wp_test_caps'][AccessKitKernel::CAPABILITIES[$key]] = true;
        }
    }

    /**
     * A login as WordPress keeps it: a session token of the user, and the
     * cookie that names both.
     */
    protected function openSession(int|string $id): string
    {
        return $id . '|' . WP_Session_Tokens::get_instance((int) $id)->create(time() + 3600);
    }

    /**
     * WordPress reads the cookie of the request and takes nobody in when the
     * token is no longer one of the user.
     */
    protected function actWithSession(string $session): void
    {
        [$id, $token] = explode('|', $session);
        $this->actAsAnonymous();
        $GLOBALS['__wp_test_session_token'] = $token;

        if (WP_Session_Tokens::get_instance((int) $id)->verify($token)) {
            $this->actAsUser((int) $id);
        }
    }

    /**
     * A requirement as the reader builds one from `#[Auth(capabilities: [...])]`.
     */
    protected function requirement(string $key): CapabilityRequirement
    {
        return new CapabilityRequirement(reference: new CapabilityReference($key));
    }

    /**
     * A new verifier of the plugin, for the kit's stateless cases.
     */
    protected function hostCsrfVerifier(): ?AbstractCsrfTokenVerifier
    {
        return new WpNonceVerifier(new WpComponentContext(AccessKitKernel::COMPONENT, '1.0.0'), $this->wpAuthenticator());
    }

    protected function compiledGate(): AccessGate
    {
        $gate = AccessKitKernel::get(HttpKernelFactory::ACCESS_GATE_ID);
        self::assertInstanceOf(AccessGate::class, $gate);

        return $gate;
    }

    protected function wpAuthenticator(): WpAuthenticator
    {
        $authenticator = $this->authenticator();
        self::assertInstanceOf(WpAuthenticator::class, $authenticator);

        return $authenticator;
    }

    /**
     * The plugin's request factory, the one the entries build with.
     */
    protected function factory(): WpRequestFactory
    {
        return new WpRequestFactory(false, $this->wpAuthenticator());
    }

    /**
     * A port the compiled gate holds.
     *
     * @template T of object
     *
     * @param class-string<T> $type
     *
     * @return T
     */
    private function port(AccessGate $gate, string $property, string $type): object
    {
        $port = (fn (): mixed => $this->{$property})->call($gate);
        self::assertInstanceOf($type, $port);

        return $port;
    }
}
