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

use Middag\Framework\Kernel\Container\HostVisibilityPass;
use Middag\WordPress\Admin\AdminRouteRegistrar;
use Middag\WordPress\Http\EntryResponder;
use Middag\WordPress\Tests\Admin\AdminEntryTestCase;
use Middag\WordPress\Tests\Bus\Fixture\RecordingLogger;
use Middag\WordPress\Tests\Runtime\Fixture\AdminKernel;
use Middag\WordPress\Tests\Runtime\Fixture\TerminateRecorder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * The end of a whole response on an entry (WP-007, rule 13): the emitter
 * sends it, the kernel terminates, then the entry ends the request; a
 * failing emit is logged and the kernel still terminates before the end.
 *
 * @internal
 */
#[CoversClass(EntryResponder::class)]
#[CoversClass(AdminRouteRegistrar::class)]
final class EntryResponderTest extends AdminEntryTestCase
{
    public const string LOGGER_ID = 'test.entry_logger';

    #[Test]
    public function theEntryEmitsThenTerminatesThenEnds(): void
    {
        $this->wireEntry();
        $this->grant('things.view');
        $this->boot();
        $this->request('admin.php', ['page' => 'admin-fixture-things', 'route' => '/things/data']);

        $this->adminInit();

        self::assertTrue($this->ended);
        self::assertSame(['emit', 'terminate', 'end'], RecordingEmitter::$events);
    }

    #[Test]
    public function aFailedEmitIsLoggedAndTheKernelStillTerminatesBeforeTheEnd(): void
    {
        $this->wireEntry();
        $this->grant('things.view');
        $this->boot();
        $this->request('admin.php', ['page' => 'admin-fixture-things', 'route' => '/things/data']);
        RecordingEmitter::$failure = new RuntimeException('the SAPI failed');

        $this->adminInit();

        self::assertTrue($this->ended, 'the request still ends');
        self::assertSame(['emit', 'terminate', 'end'], RecordingEmitter::$events);
        self::assertSame(['The admin response could not be emitted: {exception}'], $this->errors());
    }

    /**
     * @return list<string>
     */
    public static function errorsOf(RecordingLogger $logger): array
    {
        return array_values(array_map(
            static fn (array $record): string => $record['message'],
            array_filter($logger->records, static fn (array $record): bool => $record['level'] === 'error'),
        ));
    }

    /**
     * @return list<string>
     */
    private function errors(): array
    {
        $logger = AdminKernel::get(self::LOGGER_ID);
        self::assertInstanceOf(RecordingLogger::class, $logger);

        return self::errorsOf($logger);
    }

    private function wireEntry(): void
    {
        TerminateRecorder::$terminated = [];
        TerminateRecorder::$failure = null;
        AdminKernel::$change = static function (ContainerBuilder $builder): void {
            self::useRecordingEmitter($builder);
            $builder->register(TerminateRecorder::class, TerminateRecorder::class)->addTag('kernel.event_subscriber');
            $builder->register(self::LOGGER_ID, RecordingLogger::class)->addTag(HostVisibilityPass::HOST_ENTRY_TAG);
            $builder->setAlias(LoggerInterface::class, self::LOGGER_ID);
        };
    }
}
