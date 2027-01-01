<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Http;

use Middag\Framework\Http\DependencyInjection\ReservedListenerPriorityPass;
use Middag\Framework\Http\EventListener\InertiaResponseListener;
use Middag\Framework\Http\EventListener\RouteAccessListener;
use Middag\Framework\Http\HttpKernelFactory;
use Middag\Framework\Http\Security\CsrfTokenShareListener;
use Middag\Framework\Kernel\Container\EventDispatcherRegistrar;
use Middag\WordPress\Runtime\WpAccessCheck;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Tests\Runtime\Fixture\AdminKernel;
use Middag\WordPress\Tests\Runtime\Fixture\FrontKernel;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpKernel\KernelEvents;

require_once __DIR__ . '/../stubs/wp-request-stubs.php';

/**
 * WP-008, rule 1: in the booted kernel of a plugin the framework's
 * `RouteAccessListener` is the first listener on `kernel.controller`, at
 * priority 128, on the compiled access gate; no listener that decides something
 * runs before it or beside it, and every listener in the reserved range is the framework's.
 *
 * @internal
 */
final class KernelListenerOrderTest extends TestCase
{
    protected function setUp(): void
    {
        WpKernel::resetAll();
        $GLOBALS['__wp_test_did_action'] = ['init' => 1];
        $GLOBALS['__wp_test_actions'] = [];
        $GLOBALS['__wp_test_options'] = ['home' => 'https://example.test', 'siteurl' => 'https://example.test'];
    }

    protected function tearDown(): void
    {
        WpKernel::resetAll();
        AdminKernel::$change = null;
        FrontKernel::$change = null;
        unset($GLOBALS['__wp_test_did_action'], $GLOBALS['__wp_test_actions'], $GLOBALS['__wp_test_options']);
    }

    #[Test]
    public function gateRunsFirstOnKernelController(): void
    {
        foreach ([AdminKernel::class, FrontKernel::class] as $kernel) {
            $kernel::init();

            $dispatcher = $kernel::get(EventDispatcherRegistrar::SERVICE_ID);
            self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher, $kernel);
            $access = $kernel::get(WpAccessCheck::LISTENER_ID);
            self::assertInstanceOf(RouteAccessListener::class, $access, $kernel);
            self::assertSame($kernel::get(HttpKernelFactory::ACCESS_GATE_ID), (new ReflectionProperty(RouteAccessListener::class, 'gate'))->getValue($access), $kernel);

            // The framework may note, before the gate, which action the route has. That decides nothing.
            $listeners = array_values(array_filter(
                $dispatcher->getListeners(KernelEvents::CONTROLLER),
                static fn (mixed $listener): bool => !\is_array($listener) || !$listener[0] instanceof InertiaResponseListener,
            ));
            self::assertNotSame([], $listeners, $kernel);

            // The first listener is the access listener, at 128.
            self::assertSame([$access, '__invoke'], $listeners[0], $kernel);
            self::assertSame(128, $dispatcher->getListenerPriority(KernelEvents::CONTROLLER, $listeners[0]), $kernel);

            $order = [];

            foreach (\array_slice($listeners, 1) as $listener) {
                $priority = (int) $dispatcher->getListenerPriority(KernelEvents::CONTROLLER, $listener);
                $class = \is_array($listener) && \is_object($listener[0]) ? $listener[0]::class : (get_debug_type($listener));

                // Nothing beside the gate: every other listener runs after it.
                self::assertLessThan(128, $priority, $kernel . ': ' . $class);
                self::assertNotInstanceOf(RouteAccessListener::class, \is_array($listener) ? $listener[0] : $listener, $kernel . ': a second access listener');

                // The reserved range belongs to the framework.
                if ($priority >= ReservedListenerPriorityPass::RESERVED_FROM) {
                    self::assertStringStartsWith('Middag\Framework\\', $class, $kernel . ': ' . $class . ' at ' . $priority);
                }

                $order[$class] = $priority;
            }

            // The token is shared after the gate accepted (WP-004, rule 12).
            self::assertSame(118, $order[CsrfTokenShareListener::class] ?? null, $kernel);

            WpKernel::resetAll();
        }
    }
}
