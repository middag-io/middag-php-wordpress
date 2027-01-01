<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Runtime;

use Closure;
use LogicException;
use Middag\Framework\Http\Contract\AuthenticatorInterface;
use Middag\Framework\Http\Contract\CapabilityCheckerInterface;
use Middag\Framework\Http\EventListener\RouteAccessListener;
use Middag\Framework\Http\HttpKernelFactory;
use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Http\Security\AccessGate;
use Middag\Framework\Http\Security\AccessRequirementReader;
use Middag\Framework\Http\Security\CsrfTokenVerifierInterface;
use Middag\Framework\Http\Session\HostSessionStorage;
use Middag\WordPress\Exception\KernelBootException;
use Middag\WordPress\Http\Auth\WpAuthenticator;
use Middag\WordPress\Http\DependencyInjection\WpAccessPass;
use Middag\WordPress\Http\Session\WpSessionStorage;
use Middag\WordPress\Http\WpRequestFactory;
use Middag\WordPress\Runtime\WpAccessCheck;
use Middag\WordPress\Runtime\WpBootstrap;
use Middag\WordPress\Runtime\WpComponentContext;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Runtime\WpPluginOptions;
use Middag\WordPress\Security\WpCallbackGate;
use Middag\WordPress\Security\WpCapabilityChecker;
use Middag\WordPress\Security\WpCapabilityMap;
use Middag\WordPress\Security\WpNonceVerifier;
use Middag\WordPress\Tests\Runtime\Fixture\AccessPortsKernel;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionProperty;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

/**
 * WP-008, rule 2: `WpBootstrap::configure()` binds every access port, the
 * callback gate and the compile check, always; the authenticator is
 * `WpAuthenticator` and no plugin binds another one.
 *
 * @internal
 */
final class WpBootstrapAccessTest extends TestCase
{
    protected function setUp(): void
    {
        WpKernel::resetAll();
        AccessPortsKernel::$change = null;
    }

    protected function tearDown(): void
    {
        WpKernel::resetAll();
        AccessPortsKernel::$change = null;
    }

    #[Test]
    public function configureBindsEveryAccessPort(): void
    {
        $builder = new ContainerBuilder();
        (new WpBootstrap(
            new WpComponentContext('acme', '1.0.0'),
            new WpPluginOptions(pluginFile: '/var/www/wp-content/plugins/acme/acme.php', componentName: 'acme', tablePrefix: 'acme_'),
        ))->configure($builder);

        // The three ports of the gate.
        self::assertSame(WpAuthenticator::class, (string) $builder->getAlias(AuthenticatorInterface::class));
        self::assertSame(WpAuthenticator::class, $builder->findDefinition(AuthenticatorInterface::class)->getClass());
        self::assertSame(WpCapabilityChecker::class, $builder->findDefinition(CapabilityCheckerInterface::class)->getClass());
        self::assertEquals(new Reference(WpCapabilityMap::class), $builder->findDefinition(CapabilityCheckerInterface::class)->getArgument(0));
        self::assertSame(WpNonceVerifier::class, $builder->findDefinition(CsrfTokenVerifierInterface::class)->getClass());
        self::assertEquals(new Reference(WpAuthenticator::class), $builder->findDefinition(CsrfTokenVerifierInterface::class)->getArgument(1));

        // The host session storage, which makes the gate session-bound (WP-013).
        self::assertSame(WpSessionStorage::class, $builder->findDefinition(HostSessionStorage::class)->getClass());

        // The callback gate, on the kernel's own gate, reader and request factory.
        self::assertSame(WpCallbackGate::class, $builder->getDefinition(WpCallbackGate::class)->getClass());
        self::assertEquals([
            new Reference(HttpKernelFactory::ACCESS_GATE_ID),
            new Reference(HttpKernelFactory::ACCESS_READER_ID),
            new Reference(WpRequestFactory::class),
            new Reference(CsrfTokenVerifierInterface::class),
            new Reference(LoggerInterface::class),
            new Reference(WpAuthenticator::class),
        ], $builder->getDefinition(WpCallbackGate::class)->getArguments());

        // The compile check of rule 4.
        $passes = array_filter($builder->getCompilerPassConfig()->getBeforeOptimizationPasses(), static fn (object $pass): bool => $pass instanceof WpAccessPass);
        self::assertCount(1, $passes);

        // In the compiled container: the gate decides with the three ports
        // under RequireLogin, session-bound, and the callback gate holds that
        // gate and the kernel's reader.
        AccessPortsKernel::init();
        $gate = AccessPortsKernel::get(HttpKernelFactory::ACCESS_GATE_ID);
        self::assertInstanceOf(AccessGate::class, $gate);
        self::assertSame(AccessDefault::RequireLogin, $this->property(AccessGate::class, $gate, 'default'));
        self::assertTrue($this->property(AccessGate::class, $gate, 'sessionBound'));
        self::assertInstanceOf(WpAuthenticator::class, $this->property(AccessGate::class, $gate, 'authenticator'));
        self::assertInstanceOf(WpCapabilityChecker::class, $this->property(AccessGate::class, $gate, 'capabilities'));
        self::assertInstanceOf(WpNonceVerifier::class, $this->property(AccessGate::class, $gate, 'csrf'));

        $callbacks = AccessPortsKernel::get(WpCallbackGate::class);
        self::assertInstanceOf(WpCallbackGate::class, $callbacks);
        self::assertSame($gate, $this->property(WpCallbackGate::class, $callbacks, 'gate'));
        self::assertInstanceOf(AccessRequirementReader::class, $this->property(WpCallbackGate::class, $callbacks, 'reader'));
        $listener = AccessPortsKernel::get(WpAccessCheck::LISTENER_ID);
        self::assertInstanceOf(RouteAccessListener::class, $listener);
        self::assertSame($this->property(RouteAccessListener::class, $listener, 'reader'), $this->property(WpCallbackGate::class, $callbacks, 'reader'), "the kernel listener's reader");
    }

    #[Test]
    public function theAuthenticatorIsNotReplaceable(): void
    {
        $changes = [
            'another authenticator bound to the port' => static function (ContainerBuilder $builder): void {
                $builder->register('plugin.authenticator', PluginAuthenticator::class);
                $builder->setAlias(AuthenticatorInterface::class, 'plugin.authenticator');
            },
            'the port registered as another class' => static function (ContainerBuilder $builder): void {
                $builder->removeAlias(AuthenticatorInterface::class);
                $builder->register(AuthenticatorInterface::class, PluginAuthenticator::class);
            },
            'the WordPress authenticator replaced' => static function (ContainerBuilder $builder): void {
                $builder->register(WpAuthenticator::class, PluginAuthenticator::class);
            },
            'the authenticator decorated' => static function (ContainerBuilder $builder): void {
                $builder->register('plugin.authenticator', PluginAuthenticator::class)->setDecoratedService(AuthenticatorInterface::class);
            },
        ];

        foreach ($changes as $case => $change) {
            WpKernel::resetAll();
            $this->assertTheBootFails($change, $case);
        }

        // The library's own wiring boots.
        WpKernel::resetAll();
        AccessPortsKernel::$change = null;
        AccessPortsKernel::init();
        $gate = AccessPortsKernel::get(HttpKernelFactory::ACCESS_GATE_ID);
        self::assertInstanceOf(AccessGate::class, $gate);
        self::assertInstanceOf(WpAuthenticator::class, $this->property(AccessGate::class, $gate, 'authenticator'));
    }

    /**
     * @param Closure(ContainerBuilder): void $change
     */
    private function assertTheBootFails(Closure $change, string $case): void
    {
        AccessPortsKernel::$change = $change;
        AccessPortsKernel::init();

        try {
            AccessPortsKernel::container();
            self::fail($case . ': the boot must fail.');
        } catch (KernelBootException $kernelBootException) {
            $cause = $kernelBootException->getPrevious();
            self::assertInstanceOf(LogicException::class, $cause, $case);
            self::assertStringContainsStringIgnoringCase('authenticator', $cause->getMessage(), $case);
        }
    }

    private function property(string $class, object $object, string $name): mixed
    {
        return (new ReflectionProperty($class, $name))->getValue($object);
    }
}

/**
 * An authenticator a plugin would bind instead of the WordPress one.
 *
 * @internal
 */
final class PluginAuthenticator implements AuthenticatorInterface
{
    public function login(int|string $userId, array $attributes = []): void {}

    public function endAllSessions(int|string $userId, bool $keepCurrent = false): void {}

    public function logout(): void {}

    public function check(): bool
    {
        return true;
    }

    public function id(): int
    {
        return 1;
    }

    public function user(): ?array
    {
        return null;
    }

    public function loginPath(): string
    {
        return '/login';
    }
}
