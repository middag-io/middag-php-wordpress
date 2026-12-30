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

use Middag\WordPress\Http\Routing\PublicRouteRegistrar;
use Middag\WordPress\Runtime\WpBootstrap;
use Middag\WordPress\Tests\Http\Routing\FrontEntryTestCase;
use Middag\WordPress\Tests\Runtime\Fixture\Front\OrdersController;
use Middag\WordPress\Tests\Runtime\Fixture\FrontKernel;
use Middag\WordPress\Tests\Runtime\Fixture\StaticRecordingLogger;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Throwable;

/**
 * WP-009 rule 11, through a real plugin kernel: a failure inside the kernel
 * is logged exactly once, by Symfony's `ErrorListener` over the container
 * logger, at Symfony's level; the renderer and the emitter write no line. A
 * logger that throws does not change the response.
 *
 * @internal
 */
final class ErrorListenerLoggingTest extends FrontEntryTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        StaticRecordingLogger::reset();
        $wire = FrontKernel::$change;
        FrontKernel::$change = static function (ContainerBuilder $builder) use ($wire): void {
            $wire?->__invoke($builder);
            $builder->register(WpBootstrap::INNER_LOGGER_ID, StaticRecordingLogger::class);
        };
        FrontKernel::$routes = static function (PublicRouteRegistrar $public): void {
            $public->addRoute('explode', '/explode', OrdersController::class, 'explode', [], ['GET']);
            $public->addRoute('adapter', '/adapter', OrdersController::class, 'explodeInTheAdapter', [], ['GET']);
        };
    }

    protected function tearDown(): void
    {
        StaticRecordingLogger::reset();
        parent::tearDown();
    }

    #[Test]
    public function oneLineOneLevel(): void
    {
        $this->boot();
        StaticRecordingLogger::reset(); // The line of the version that started.
        $this->request('/explode');

        $this->templateRedirect();

        self::assertSame(500, $this->emitter()->status);
        self::assertCount(1, StaticRecordingLogger::$records, 'one line for one failure: the renderer and the emitter log nothing');
        $record = StaticRecordingLogger::$records[0];
        self::assertSame('critical', $record['level'], "Symfony's level for an uncaught throwable that is no HTTP exception");
        self::assertStringStartsWith('Uncaught PHP Exception ' . RuntimeException::class, $record['message']);
        self::assertInstanceOf(Throwable::class, $record['context']['exception'] ?? null, 'the exception object travels in the context');
    }

    #[Test]
    public function anAdapterExceptionIsLoggedOnceToo(): void
    {
        $this->boot();
        StaticRecordingLogger::reset(); // The line of the version that started.
        $this->request('/adapter');

        $this->templateRedirect();

        self::assertSame(500, $this->emitter()->status);
        self::assertCount(1, StaticRecordingLogger::$records);
        self::assertStringStartsWith('Uncaught PHP Exception', StaticRecordingLogger::$records[0]['message']);
    }

    #[Test]
    public function aFailingLoggerDoesNotChangeTheResponse(): void
    {
        $this->boot();
        $this->request('/explode');
        $this->templateRedirect();
        $answer = fn (): array => [$this->emitter()->status, preg_replace('#<code>[0-9a-f]{16}</code>#', '', $this->emitter()->body)];
        $logged = $answer();

        $this->resetPlugin();
        StaticRecordingLogger::reset();
        StaticRecordingLogger::$fail = true;
        $this->boot();
        StaticRecordingLogger::reset(); // The line of the version that started.
        $this->request('/explode');
        $this->templateRedirect();

        self::assertTrue($this->ended);
        self::assertSame($logged, $answer());
        self::assertSame([], StaticRecordingLogger::$records);
    }
}
