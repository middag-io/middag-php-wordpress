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
use Middag\Framework\Http\Contract\AuthenticatorInterface;
use Middag\Framework\Http\Contract\CapabilityCheckerInterface;
use Middag\Framework\Http\HttpKernelFactory;
use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Http\Security\AccessGate;
use Middag\Framework\Http\Security\CsrfTokenVerifierInterface;
use Middag\WordPress\Exception\KernelBootException;
use Middag\WordPress\Http\Auth\WpAuthenticator;
use Middag\WordPress\Runtime\WpAccessPortsPass;
use Middag\WordPress\Runtime\WpBootstrap;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Security\WpCapabilityChecker;
use Middag\WordPress\Security\WpNonceVerifier;
use Middag\WordPress\Tests\Runtime\Fixture\AccessPortsKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * WP-004 and WP-008: the access gate of a compiled WordPress container decides
 * with the three ports WpBootstrap binds, and a container without any one of
 * them fails its boot instead of falling back to a public default with the
 * CSRF step off.
 *
 * @internal
 */
#[CoversClass(WpBootstrap::class)]
#[CoversClass(WpAccessPortsPass::class)]
final class WpBootstrapAccessCompositionTest extends TestCase
{
    protected function setUp(): void
    {
        WpKernel::resetAll();
        AccessPortsKernel::$unbind = null;
    }

    protected function tearDown(): void
    {
        WpKernel::resetAll();
        AccessPortsKernel::$unbind = null;
    }

    #[Test]
    public function theCompiledGateDecidesWithTheThreeWordPressPorts(): void
    {
        AccessPortsKernel::init();

        $gate = AccessPortsKernel::get(HttpKernelFactory::ACCESS_GATE_ID);

        self::assertInstanceOf(AccessGate::class, $gate);
        self::assertInstanceOf(WpAuthenticator::class, $this->property($gate, 'authenticator'));
        self::assertInstanceOf(WpCapabilityChecker::class, $this->property($gate, 'capabilities'));
        self::assertInstanceOf(WpNonceVerifier::class, $this->property($gate, 'csrf'));
        self::assertSame(AccessDefault::RequireLogin, $this->property($gate, 'default'));
        self::assertTrue($gate->hasAuthenticator());
        self::assertTrue($gate->appliesCsrf());
    }

    #[Test]
    public function withoutTheAuthenticatorTheBootFails(): void
    {
        $this->assertTheBootFailsWithout(AuthenticatorInterface::class);
    }

    #[Test]
    public function withoutTheCapabilityCheckerTheBootFails(): void
    {
        $this->assertTheBootFailsWithout(CapabilityCheckerInterface::class);
    }

    #[Test]
    public function withoutTheCsrfVerifierTheBootFails(): void
    {
        $this->assertTheBootFailsWithout(CsrfTokenVerifierInterface::class);
    }

    private function assertTheBootFailsWithout(string $port): void
    {
        AccessPortsKernel::$unbind = $port;
        AccessPortsKernel::init();

        try {
            AccessPortsKernel::container();
            self::fail(sprintf('A container without %s must fail the boot.', $port));
        } catch (KernelBootException $kernelBootException) {
            $cause = $kernelBootException->getPrevious();
            self::assertInstanceOf(LogicException::class, $cause);
            self::assertStringContainsString(sprintf('The access port %s is not bound', $port), $cause->getMessage());
        }
    }

    private function property(AccessGate $gate, string $name): mixed
    {
        return (new ReflectionProperty(AccessGate::class, $name))->getValue($gate);
    }
}
