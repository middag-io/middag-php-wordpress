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

use InvalidArgumentException;
use LogicException;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Tests\Fixture\Acme\Greeter;
use Middag\WordPress\Tests\Fixture\Acme\GreeterConsumer;
use Middag\WordPress\Tests\Fixture\Acme\GreeterController;
use Middag\WordPress\Tests\Fixture\Acme\GreeterFacade;
use Middag\WordPress\Tests\Runtime\Fixture\AcmeKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * WP-011, "Facades": `swap()` rebinds every later resolution of an accessor in
 * the product's own container.
 *
 * @internal
 */
#[CoversClass(WpKernel::class)]
final class KernelSwapTest extends TestCase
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
    public function aSwapReachesTheFacadeAndKernelGet(): void
    {
        // The facade caches its root: read it before the swap.
        self::assertSame('hello', GreeterFacade::getFacadeRoot()->greet());

        $fake = new class extends Greeter {
            public function greet(): string
            {
                return 'swapped';
            }
        };

        AcmeKernel::swap(Greeter::class, $fake);

        self::assertSame($fake, GreeterFacade::getFacadeRoot());
        self::assertSame($fake, AcmeKernel::get(Greeter::class));
    }

    #[Test]
    public function aSwapReachesAnActionArgument(): void
    {
        $fake = new class extends Greeter {
            public function greet(): string
            {
                return 'swapped';
            }
        };

        AcmeKernel::swap(Greeter::class, $fake);

        $request = Request::create('/greet');
        $request->attributes->set('_controller', GreeterController::class);

        $kernel = AcmeKernel::get('http_kernel');
        self::assertInstanceOf(HttpKernelInterface::class, $kernel);

        self::assertSame('swapped', $kernel->handle($request)->getContent());
    }

    #[Test]
    public function aNonAccessorIsRefused(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('not a registered accessor');

        AcmeKernel::swap('fixture.not.an.accessor', new stdClass());
    }

    #[Test]
    public function aWrongTypeIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(Greeter::class);

        AcmeKernel::swap(Greeter::class, new stdClass());
    }

    #[Test]
    public function aServiceBuiltBeforeKeepsTheOriginal(): void
    {
        $consumer = AcmeKernel::get(GreeterConsumer::class);
        self::assertInstanceOf(GreeterConsumer::class, $consumer);
        $original = $consumer->greeter;

        $fake = new Greeter();
        AcmeKernel::swap(Greeter::class, $fake);

        self::assertSame($original, $consumer->greeter);
        self::assertSame($fake, AcmeKernel::get(Greeter::class));
        self::assertNotSame($fake, $original);
    }

    #[Test]
    public function aServiceBuiltAfterTheSwapReceivesIt(): void
    {
        $fake = new Greeter();
        AcmeKernel::swap(Greeter::class, $fake);

        $consumer = AcmeKernel::get(GreeterConsumer::class);

        self::assertInstanceOf(GreeterConsumer::class, $consumer);
        self::assertSame($fake, $consumer->greeter);
    }
}
