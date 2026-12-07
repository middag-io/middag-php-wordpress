<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Http\Routing;

use Closure;
use Middag\Framework\Kernel\Container\HostVisibilityPass;
use Middag\WordPress\Http\Routing\PublicRouteRegistrar;
use Middag\WordPress\Tests\Bus\Fixture\RecordingLogger;
use Middag\WordPress\Tests\Http\EntryResponderTest;
use Middag\WordPress\Tests\Http\RecordingEmitter;
use Middag\WordPress\Tests\Runtime\Fixture\FrontKernel;
use Middag\WordPress\Tests\Runtime\Fixture\TerminateRecorder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * The end of a front response (WP-007, rule 13): emit, then the kernel's
 * terminate, then the end of the request; a failing emit is logged and the
 * kernel still terminates before the end.
 *
 * @internal
 */
#[CoversClass(PublicRouteRegistrar::class)]
final class FrontEmissionOrderTest extends FrontEntryTestCase
{
    private const string LOGGER_ID = 'test.front_order_logger';

    protected function setUp(): void
    {
        parent::setUp();
        TerminateRecorder::$failure = null;
        $front = FrontKernel::$change;
        FrontKernel::$change = static function (ContainerBuilder $builder) use ($front): void {
            if ($front instanceof Closure) {
                $front($builder);
            }

            $builder->register(TerminateRecorder::class, TerminateRecorder::class)->addTag('kernel.event_subscriber');
            $builder->register(self::LOGGER_ID, RecordingLogger::class)->addTag(HostVisibilityPass::HOST_ENTRY_TAG);
            $builder->setAlias(LoggerInterface::class, self::LOGGER_ID);
        };
    }

    #[Test]
    public function theFrontEntryEmitsThenTerminatesThenEnds(): void
    {
        $this->boot();
        $this->request('/hello');

        $this->templateRedirect();

        self::assertTrue($this->ended);
        self::assertSame(['emit', 'terminate', 'end'], RecordingEmitter::$events);
    }

    #[Test]
    public function aFailedFrontEmitIsLoggedAndTheKernelStillTerminatesBeforeTheEnd(): void
    {
        $this->boot();
        $this->request('/hello');
        RecordingEmitter::$failure = new RuntimeException('the SAPI failed');

        $this->templateRedirect();

        self::assertTrue($this->ended);
        self::assertSame(['emit', 'terminate', 'end'], RecordingEmitter::$events);
        $logger = FrontKernel::get(self::LOGGER_ID);
        self::assertInstanceOf(RecordingLogger::class, $logger);
        self::assertSame(['The front response could not be emitted: {exception}'], EntryResponderTest::errorsOf($logger));
    }
}
