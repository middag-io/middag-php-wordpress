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

use Middag\Framework\Http\EventListener\RouteAccessListener;
use Middag\Framework\Http\HttpKernelFactory;
use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Http\Security\AccessGate;
use Middag\WordPress\Http\Auth\WpAuthenticator;
use Middag\WordPress\Runtime\WpAccessCheck;
use Middag\WordPress\Runtime\WpContainerCache;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Security\WpCapabilityChecker;
use Middag\WordPress\Security\WpNonceVerifier;
use Middag\WordPress\Tests\Fixture\Orders\Widget;
use Middag\WordPress\Tests\Runtime\Fixture\DumpKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use ReflectionProperty;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * WP-011, "Compiled container and its dump", control a: the dump starts with
 * the `ABSPATH` guard, and a warm boot runs the dumped class, whose access
 * gate decides with the WordPress ports (WP-008, rule 3).
 *
 * @internal
 */
#[CoversClass(WpContainerCache::class)]
#[CoversClass(WpKernel::class)]
final class ContainerDumpGuardTest extends DumpTestCase
{
    #[Test]
    public function theFileStartsWithTheAbspathGuard(): void
    {
        DumpKernel::init();

        $files = $this->dumpFiles();
        self::assertCount(1, $files);
        self::assertStringStartsWith("<?php\n\n" . WpContainerCache::ABSPATH_GUARD . "\n", (string) file_get_contents($files[0]));
    }

    #[Test]
    public function aWarmBootRunsTheDumpedClass(): void
    {
        DumpKernel::init();
        self::assertInstanceOf(ContainerBuilder::class, DumpKernel::container());

        WpKernel::resetAll();
        DumpKernel::init();

        $container = DumpKernel::container();
        self::assertNotInstanceOf(ContainerBuilder::class, $container);
        self::assertStringStartsWith('MiddagWpContainer_dumped_', $container::class);
        self::assertInstanceOf(Widget::class, DumpKernel::get(Widget::class));
        self::assertInstanceOf(DumpKernel::class, DumpKernel::get(WpKernel::class));

        // The dump the access check verified decides with the WordPress ports.
        $gate = DumpKernel::get(HttpKernelFactory::ACCESS_GATE_ID);
        self::assertInstanceOf(AccessGate::class, $gate);
        self::assertInstanceOf(WpAuthenticator::class, $this->property(AccessGate::class, $gate, 'authenticator'));
        self::assertInstanceOf(WpCapabilityChecker::class, $this->property(AccessGate::class, $gate, 'capabilities'));
        self::assertInstanceOf(WpNonceVerifier::class, $this->property(AccessGate::class, $gate, 'csrf'));
        self::assertSame(AccessDefault::RequireLogin, $this->property(AccessGate::class, $gate, 'default'));

        $listener = DumpKernel::get(WpAccessCheck::LISTENER_ID);
        self::assertInstanceOf(RouteAccessListener::class, $listener);
        self::assertSame($gate, $this->property(RouteAccessListener::class, $listener, 'gate'));
    }

    /**
     * @param class-string $class
     */
    private function property(string $class, object $object, string $name): mixed
    {
        return (new ReflectionProperty($class, $name))->getValue($object);
    }
}
