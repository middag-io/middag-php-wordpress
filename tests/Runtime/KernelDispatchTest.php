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

use Middag\Framework\Exception\MiddagLifecycleViolationException;
use Middag\Framework\Kernel\Container\EventDispatcherRegistrar;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Tests\Runtime\Fixture\AcmeKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;
use stdClass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * WP-011, "Facades": `dispatch()` has the signature of Symfony's dispatcher
 * and wraps nothing.
 *
 * @internal
 */
#[CoversClass(WpKernel::class)]
final class KernelDispatchTest extends TestCase
{
    protected function setUp(): void
    {
        WpKernel::resetAll();
        AcmeKernel::init();
    }

    protected function tearDown(): void
    {
        WpKernel::resetAll();
    }

    #[Test]
    public function theEventNameDefaultsToTheClass(): void
    {
        $heard = [];
        $dispatcher = $this->dispatcher();
        $dispatcher->addListener(stdClass::class, static function (object $event, string $name) use (&$heard): void {
            $heard[] = $name;
        });
        $dispatcher->addListener('acme.named', static function (object $event, string $name) use (&$heard): void {
            $heard[] = $name;
        });

        $event = new stdClass();

        self::assertSame($event, AcmeKernel::dispatch($event));
        self::assertSame($event, AcmeKernel::dispatch($event, 'acme.named'));
        self::assertSame([stdClass::class, 'acme.named'], $heard);
    }

    #[Test]
    public function aMissingDispatcherNamesTheRegistrar(): void
    {
        // A container compiled without the framework passes has no dispatcher.
        $bare = new ContainerBuilder();
        $bare->compile();

        $kernel = AcmeKernel::get(WpKernel::class);
        (new ReflectionProperty(WpKernel::class, 'container'))->setValue($kernel, $bare);

        try {
            AcmeKernel::dispatch(new stdClass());
            self::fail('A container with no event dispatcher must fail the dispatch.');
        } catch (MiddagLifecycleViolationException $middagLifecycleViolationException) {
            self::assertStringContainsString(EventDispatcherRegistrar::class, $middagLifecycleViolationException->getMessage());
        }
    }

    #[Test]
    public function aListenerExceptionIsNotWrapped(): void
    {
        $thrown = new RuntimeException('the listener failed');
        $this->dispatcher()->addListener(stdClass::class, static function () use ($thrown): never {
            throw $thrown;
        });

        try {
            AcmeKernel::dispatch(new stdClass());
            self::fail('The listener exception must reach the caller.');
        } catch (RuntimeException $runtimeException) {
            self::assertSame($thrown, $runtimeException);
        }
    }

    private function dispatcher(): EventDispatcherInterface
    {
        $dispatcher = AcmeKernel::get(EventDispatcherRegistrar::SERVICE_ID);
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);

        return $dispatcher;
    }
}
