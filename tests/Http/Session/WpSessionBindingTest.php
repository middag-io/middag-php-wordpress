<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Http\Session;

use Middag\Framework\Http\HttpKernelFactory;
use Middag\Framework\Http\Security\CsrfTokenShareListener;
use Middag\Framework\Http\Security\CsrfTokenVerifierInterface;
use Middag\Framework\Http\Session\FlashShareListener;
use Middag\Framework\Http\Session\HostSession;
use Middag\Framework\Http\Session\RequestSessionListener;
use Middag\Framework\Http\Session\SaveSessionListener;
use Middag\Framework\Http\Session\SessionCacheControlListener;
use Middag\Framework\Http\Session\SessionStorageFactory;
use Middag\Framework\Http\Session\SessionTarget;
use Middag\Framework\Kernel\Container\EventDispatcherRegistrar;
use Middag\WordPress\Http\Session\WpFlashRestoreListener;
use Middag\WordPress\Http\Session\WpSessionResponseListener;
use Middag\WordPress\Http\Session\WpSessionStorage;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Tests\Runtime\Fixture\AcmeKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Argument\ArgumentInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpFoundation\Session\Flash\FlashBag;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * The composition binds the storage, the `HostSession` over the Symfony
 * `FlashBag`, the session listeners and the verifier's host session (WP-013).
 *
 * @internal
 */
#[CoversClass(WpKernel::class)]
final class WpSessionBindingTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['__wp_test_actions'] = [];
        WpKernel::resetAll();
        AcmeKernel::init();
    }

    protected function tearDown(): void
    {
        WpKernel::resetAll();
        unset($GLOBALS['__wp_test_actions']);
    }

    #[Test]
    public function registersTheFourSessionListeners(): void
    {
        $listeners = $this->listeners();

        self::assertContains([KernelEvents::REQUEST, 128, RequestSessionListener::class], $listeners);
        self::assertContains([KernelEvents::REQUEST, 120, FlashShareListener::class], $listeners);
        self::assertContains([KernelEvents::RESPONSE, -1000, SessionCacheControlListener::class], $listeners);
        self::assertContains([KernelEvents::RESPONSE, -1001, WpSessionResponseListener::class], $listeners);
        self::assertContains([KernelEvents::REQUEST, 119, WpFlashRestoreListener::class], $listeners);
        self::assertContains([KernelEvents::RESPONSE, -999, WpFlashRestoreListener::class], $listeners);
        self::assertContains([KernelEvents::CONTROLLER, 118, CsrfTokenShareListener::class], $listeners, 'the page shares csrfToken from the verifier');
        self::assertSame([], array_filter($listeners, static fn (array $listener): bool => $listener[2] === SaveSessionListener::class), 'the host writes the session: no framework save listener');

        $builder = $this->builder();
        $flashes = $builder->findDefinition(HttpKernelFactory::SESSION_ID)->getArgument(1);
        $flashes = $flashes instanceof Reference ? $builder->findDefinition((string) $flashes) : $flashes;
        self::assertInstanceOf(Definition::class, $flashes);
        self::assertSame(FlashBag::class, $flashes->getClass());
        self::assertSame(['_middaglib_acme_flashes'], array_values($flashes->getArguments()));

        // The verifier consults its stateless hook only when the storage says WordPress has no session.
        $calls = $builder->findDefinition(CsrfTokenVerifierInterface::class)->getMethodCalls();
        self::assertSame('useHostSession', $calls[0][0] ?? null);
        self::assertSame(WpSessionStorage::class, (string) ($calls[0][1][0] ?? ''));
    }

    #[Test]
    public function theSessionServiceIsLazy(): void
    {
        $builder = $this->builder();
        $session = $builder->findDefinition(HttpKernelFactory::SESSION_ID);

        $factory = $session->getFactory();
        self::assertIsArray($factory);
        self::assertSame('createSession', $factory[1] ?? null, 'built on first use, a HostSession over the storage');
        $storageFactory = $factory[0] instanceof Reference ? $builder->findDefinition((string) $factory[0]) : $factory[0];
        self::assertInstanceOf(Definition::class, $storageFactory);
        self::assertSame(SessionStorageFactory::class, $storageFactory->getClass());
        self::assertSame(SessionTarget::Host, $storageFactory->getArgument(0));
        self::assertSame(WpSessionStorage::class, (string) $storageFactory->getArgument(4));

        self::assertFalse($builder->initialized(WpSessionStorage::class), 'the boot (the login hooks included) built no storage');
        self::assertFalse($builder->initialized(HttpKernelFactory::SESSION_ID));

        $built = $builder->get(HttpKernelFactory::SESSION_ID);
        self::assertInstanceOf(HostSession::class, $built);
        self::assertFalse($built->isStarted(), 'building the session reads no store');
    }

    private function builder(): ContainerBuilder
    {
        $container = AcmeKernel::container();
        self::assertInstanceOf(ContainerBuilder::class, $container);

        return $container;
    }

    /**
     * The `addListener` calls of the event dispatcher: event, priority, listener class.
     *
     * @return list<array{0: string, 1: int, 2: ?string}>
     */
    private function listeners(): array
    {
        $builder = $this->builder();
        $listeners = [];

        foreach ($builder->findDefinition(EventDispatcherRegistrar::SERVICE_ID)->getMethodCalls() as [$method, $arguments]) {
            $callable = $arguments[1][0] ?? null;

            if ($callable instanceof ArgumentInterface) {
                $callable = $callable->getValues()[0] ?? null;
            }

            if ($method === 'addListener' && $callable instanceof Reference) {
                $listeners[] = [(string) $arguments[0], (int) ($arguments[2] ?? 0), $builder->findDefinition((string) $callable)->getClass()];
            }
        }

        return $listeners;
    }
}
