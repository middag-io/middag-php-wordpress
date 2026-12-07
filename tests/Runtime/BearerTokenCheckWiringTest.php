<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Runtime;

use LogicException;
use Middag\Framework\Http\HttpKernelFactory;
use Middag\Framework\Http\Security\AccessGate;
use Middag\WordPress\Http\Auth\WpAuthenticator;
use Middag\WordPress\Http\Auth\WpBearerTokenCheck;
use Middag\WordPress\Runtime\WpBootstrap;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Security\WpNonceVerifier;
use Middag\WordPress\Tests\Runtime\Fixture\DumpKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\Request;

/**
 * WP-008 rule 7 and WP-011 ("`WpBootstrap`", ports): the plugin's
 * `WpPluginOptions::$bearerTokenCheck` reaches `WpAuthenticator` at run
 * time, on the cold and on the warm path, and the dump holds no closure.
 *
 * @internal
 */
#[CoversClass(WpBearerTokenCheck::class)]
#[CoversClass(WpBootstrap::class)]
#[CoversClass(WpKernel::class)]
final class BearerTokenCheckWiringTest extends DumpTestCase
{
    private mixed $authorization = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->authorization = $_SERVER['HTTP_AUTHORIZATION'] ?? null;
        $GLOBALS['__wp_test_serving_rest'] = true;
        $GLOBALS['__wp_test_logged_in'] = true;
        $GLOBALS['__wp_test_user_id'] = 7;
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer opaque-token';
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__wp_test_serving_rest'], $GLOBALS['__wp_test_logged_in'], $GLOBALS['__wp_test_user_id']);

        if ($this->authorization === null) {
            unset($_SERVER['HTTP_AUTHORIZATION']);
        } else {
            $_SERVER['HTTP_AUTHORIZATION'] = $this->authorization;
        }

        parent::tearDown();
    }

    #[Test]
    public function aBearerThePluginConfirmsIsStatelessAndNeedsNoNonce(): void
    {
        DumpKernel::$bearerTokenCheck = static fn (): int => 7;
        DumpKernel::init();

        [$authenticator, $verifier] = $this->ports();
        $request = $this->adoptedRequest($authenticator);

        self::assertTrue($authenticator->check());
        self::assertTrue($authenticator->isStateless($request));
        // The verifier's stateless hook accepts it, and the framework consults
        // the hook because the host session storage (WP-013) reports no
        // session for a stateless request.
        self::assertTrue($this->statelessAnswer($verifier, $request), 'The stateless hook accepts it (WP-004, rule 7).');
        self::assertTrue($verifier->isRequestValid($request, 'orders'), 'A confirmed bearer needs no nonce once the host session is wired.');
    }

    #[Test]
    public function withoutTheOptionABearerIsCookieBased(): void
    {
        DumpKernel::init();

        [$authenticator, $verifier] = $this->ports();
        $request = $this->adoptedRequest($authenticator);

        self::assertTrue($authenticator->check());
        self::assertFalse($authenticator->isStateless($request));
        self::assertNull($this->statelessAnswer($verifier, $request), 'Without the check the nonce decides.');
        self::assertFalse($verifier->isRequestValid($request, 'orders'), 'Without the check and without a nonce the request is refused.');
    }

    #[Test]
    public function aCheckThatAnswersFalseOrThrowsIsCookieBasedAndNeedsTheNonce(): void
    {
        DumpKernel::$bearerTokenCheck = static fn (): ?int => null;
        DumpKernel::init();
        [$authenticator, $verifier] = $this->ports();
        $request = $this->adoptedRequest($authenticator);
        self::assertFalse($authenticator->isStateless($request));
        self::assertFalse($verifier->isRequestValid($request, 'orders'), 'A bearer the check refuses needs the nonce.');

        WpKernel::resetAll();
        DumpKernel::$bearerTokenCheck = static fn (): never => throw new RuntimeException('token plugin down');
        DumpKernel::$directory = null;
        DumpKernel::init();
        [$authenticator, $verifier] = $this->ports();
        $request = $this->adoptedRequest($authenticator);
        self::assertFalse($authenticator->isStateless($request));
        self::assertFalse($verifier->isRequestValid($request, 'orders'), 'A bearer whose check throws needs the nonce.');
    }

    #[Test]
    public function theDumpHoldsNoClosureAndTheWarmBootReadsTheOptionAtRunTime(): void
    {
        $marker = 'bearer-marker-' . bin2hex(random_bytes(4));
        // A salt of its own: the warm boot declares the dumped class of this
        // key, which no other test of the process may reuse.
        $GLOBALS['__wp_test_salt'] = ['auth' => $marker . '-salt'];
        DumpKernel::$bearerTokenCheck = static fn (): int => $marker !== '' ? 7 : null;
        DumpKernel::init();
        self::assertInstanceOf(ContainerBuilder::class, DumpKernel::container());

        $files = $this->dumpFiles();
        self::assertCount(1, $files);
        $dump = (string) file_get_contents($files[0]);
        self::assertStringNotContainsString('bearer-marker-', $dump);
        self::assertStringNotContainsString('BearerTokenCheckWiringTest', $dump, 'No closure of the plugin is compiled into the dump.');

        // The warm boot includes the dump and binds the option it reads now.
        WpKernel::resetAll();
        DumpKernel::$bearerTokenCheck = static fn (): ?int => null;
        DumpKernel::init();
        self::assertNotInstanceOf(ContainerBuilder::class, DumpKernel::container());

        [$authenticator] = $this->ports();
        self::assertFalse($authenticator->isStateless($this->adoptedRequest($authenticator)));
    }

    #[Test]
    public function theHolderIsBoundOnceAndFailsClosedUnbound(): void
    {
        $holder = new WpBearerTokenCheck();
        self::assertNull($holder());

        $holder->bind(static fn (): int => 7);
        self::assertSame(7, $holder());

        // Only a positive integer names a user: anything else is no user.
        foreach ([true, 0, -3, '7', 7.0] as $answer) {
            $loose = new WpBearerTokenCheck();
            $loose->bind(static fn (): mixed => $answer);
            self::assertNull($loose(), var_export($answer, true));
        }

        $this->expectException(LogicException::class);
        $holder->bind(null);
    }

    /**
     * @return array{0: WpAuthenticator, 1: WpNonceVerifier}
     */
    private function ports(): array
    {
        $gate = DumpKernel::get(HttpKernelFactory::ACCESS_GATE_ID);
        self::assertInstanceOf(AccessGate::class, $gate);
        $authenticator = (new ReflectionProperty(AccessGate::class, 'authenticator'))->getValue($gate);
        $verifier = (new ReflectionProperty(AccessGate::class, 'csrf'))->getValue($gate);
        self::assertInstanceOf(WpAuthenticator::class, $authenticator);
        self::assertInstanceOf(WpNonceVerifier::class, $verifier);

        return [$authenticator, $verifier];
    }

    private function statelessAnswer(WpNonceVerifier $verifier, Request $request): ?bool
    {
        $answer = (new ReflectionMethod(WpNonceVerifier::class, 'statelessRequestIsValid'))->invoke($verifier, $request, 'orders');
        self::assertTrue($answer === null || \is_bool($answer));

        return $answer;
    }

    private function adoptedRequest(WpAuthenticator $authenticator): Request
    {
        $request = Request::create('https://example.test/wp-json/orders/v1/things', 'POST', server: ['HTTP_AUTHORIZATION' => 'Bearer opaque-token']);
        $authenticator->adopt($request);

        return $request;
    }
}
