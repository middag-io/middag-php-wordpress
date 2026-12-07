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
 * A throwable from the emit or from the kernel's terminate is logged at
 * `error` and not rethrown: the status and part of the body are out, and the
 * entry still ends the request (WP-007, rule 13).
 *
 * @internal
 */
#[CoversClass(AdminRouteRegistrar::class)]
final class EmissionFailureTest extends AdminEntryTestCase
{
    private const string LOGGER_ID = 'test.emission_logger';

    #[Test]
    public function aThrowableFromEmitOrTerminateIsLoggedNotRethrown(): void
    {
        $this->wire();
        RecordingEmitter::$failure = new RuntimeException('emit failed');
        $this->adminInit();

        self::assertTrue($this->ended);
        self::assertSame(['The admin response could not be emitted: {exception}'], $this->errors());

        $this->reboot();
        $this->grant('things.view');
        RecordingEmitter::$events = [];
        TerminateRecorder::$failure = new RuntimeException('terminate failed');
        $this->request('admin.php', ['page' => 'admin-fixture-things', 'route' => '/things/data']);
        $this->adminInit();

        self::assertTrue($this->ended);
        self::assertSame(['emit', 'terminate', 'end'], RecordingEmitter::$events);
        self::assertSame(['The kernel failed to terminate an admin request: {exception}'], $this->errors());
    }

    /**
     * @return list<string>
     */
    private function errors(): array
    {
        $logger = AdminKernel::get(self::LOGGER_ID);
        self::assertInstanceOf(RecordingLogger::class, $logger);

        return EntryResponderTest::errorsOf($logger);
    }

    private function wire(): void
    {
        TerminateRecorder::$failure = null;
        AdminKernel::$change = static function (ContainerBuilder $builder): void {
            self::useRecordingEmitter($builder);
            $builder->register(TerminateRecorder::class, TerminateRecorder::class)->addTag('kernel.event_subscriber');
            $builder->register(self::LOGGER_ID, RecordingLogger::class)->addTag(HostVisibilityPass::HOST_ENTRY_TAG);
            $builder->setAlias(LoggerInterface::class, self::LOGGER_ID);
        };
        $this->grant('things.view');
        $this->boot();
        $this->request('admin.php', ['page' => 'admin-fixture-things', 'route' => '/things/data']);
    }
}
