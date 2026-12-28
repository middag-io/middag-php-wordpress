<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Http;

use Middag\Framework\Observability\RequestId;
use Middag\WordPress\Http\WpRequestId;
use Middag\WordPress\Runtime\WpBootstrap;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Tests\Runtime\DumpTestCase;
use Middag\WordPress\Tests\Runtime\Fixture\DumpKernel;
use Middag\WordPress\Tests\Runtime\Fixture\StaticRecordingLogger;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * The id of a web request outside the kernel: the log and the answer say the
 * same one, and a command has none.
 *
 * @internal
 */
final class WpRequestIdTest extends DumpTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        WpRequestId::reset();
        StaticRecordingLogger::reset();
    }

    protected function tearDown(): void
    {
        unset($_SERVER['REQUEST_METHOD']);
        DumpKernel::$change = null;
        StaticRecordingLogger::reset();
        WpRequestId::reset();
        parent::tearDown();
    }

    #[Test]
    public function theLogOfAWebRequestSaysTheIdOfTheAnswer(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';

        self::assertSame(WpRequestId::current(), $this->idInTheLog());
    }

    #[Test]
    public function aCommandHasNoIdOfItsOwn(): void
    {
        self::assertNull(WpRequestId::service()->current());
        self::assertNull($this->idInTheLog());
    }

    #[Test]
    public function theKernelKeepsTheIdOfAWebRequestAndGivesOneInACommand(): void
    {
        $serve = function (): ?string {
            WpKernel::resetAll();
            DumpKernel::init();
            $kernel = DumpKernel::container()->get('http_kernel');
            self::assertInstanceOf(HttpKernelInterface::class, $kernel);
            $id = WpRequestId::current();
            $answer = $kernel->handle(Request::create('https://site.test/nothing'))->headers->get(RequestId::HEADER);
            self::assertTrue(RequestId::isValid($answer));

            return $answer === $id ? $answer : null;
        };

        $_SERVER['REQUEST_METHOD'] = 'GET';
        self::assertNotNull($serve());

        unset($_SERVER['REQUEST_METHOD']);
        self::assertNull($serve());
    }

    #[Test]
    public function theNextRequestHasAnotherId(): void
    {
        $id = WpRequestId::current();
        self::assertTrue(RequestId::isValid($id));

        WpRequestId::reset();
        self::assertNotSame($id, WpRequestId::current());
    }

    private function idInTheLog(): ?string
    {
        DumpKernel::$change = static function (ContainerBuilder $builder): void {
            $builder->register(WpBootstrap::INNER_LOGGER_ID, StaticRecordingLogger::class);
        };
        DumpKernel::init();
        $logger = DumpKernel::get(LoggerInterface::class);
        self::assertInstanceOf(LoggerInterface::class, $logger);
        $logger->warning('The access was refused.');

        return StaticRecordingLogger::$records[0]['context']['_trace']['requestId'];
    }
}
