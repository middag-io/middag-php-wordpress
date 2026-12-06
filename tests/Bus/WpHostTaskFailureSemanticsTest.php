<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Bus;

use Middag\Framework\Bus\Conformance\ConformanceCommand;
use Middag\Framework\Bus\Conformance\HostTaskFailureSemanticsConformanceTestCase;
use Middag\WordPress\Bus\WpMessengerHooks;
use Middag\WordPress\Bus\WpMessengerTask;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Tests\Bus\Fixture\BusWiring;
use Middag\WordPress\Tests\Bus\Fixture\SwitchableTransport;
use Middag\WordPress\Tests\Runtime\Fixture\FaultyKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Retry\RetryStrategyInterface;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Throwable;

/**
 * WP-010, rule 10, through the framework's host task kit: the task never
 * rethrows but for a failed retry or failure send, and the messenger hook of a
 * product that did not boot rethrows on Action Scheduler with one critical
 * line per process. The host settles the original by completing the action,
 * which it does exactly when the task returns.
 *
 * @internal
 */
#[CoversClass(WpMessengerTask::class)]
#[CoversClass(WpKernel::class)]
final class WpHostTaskFailureSemanticsTest extends HostTaskFailureSemanticsConformanceTestCase
{
    private SwitchableTransport $hostQueue;

    private SwitchableTransport $failure;

    private BusWiring $wiring;

    private bool $settled = false;

    private string $log = '';

    private false|string $originalLog = false;

    protected function setUp(): void
    {
        parent::setUp();

        require_once __DIR__ . '/../stubs/wp-schema-stubs.php';

        $this->hostQueue = new SwitchableTransport();
        $this->failure = new SwitchableTransport();
        $this->wiring = new BusWiring($this->hostQueue, $this->failure);
        $GLOBALS['__wp_test_actions'] = [];
        $GLOBALS['wp_filter'] = [];
        WpKernel::resetAll();

        $log = tempnam(sys_get_temp_dir(), 'wpt');
        self::assertIsString($log);
        $this->log = $log;
        $this->originalLog = ini_set('error_log', $log);
    }

    protected function tearDown(): void
    {
        ini_set('error_log', (string) $this->originalLog);
        @unlink($this->log);
        WpKernel::resetAll();
        FaultyKernel::$failAt = FaultyKernel::WIRE;
        unset($GLOBALS['__wp_test_actions'], $GLOBALS['wp_filter']);
    }

    /**
     * Rethrows after a `critical` line naming the message class and the transport.
     */
    #[Test]
    public function aFailedSendIsLoggedCritical(): void
    {
        $this->failQueueWrites();

        try {
            $this->runTask(new Envelope(new ConformanceCommand('lost', ConformanceCommand::RECOVERABLE)));
            self::fail('The task must rethrow a failed retry send.');
        } catch (Throwable) {
        }

        $critical = $this->wiring->logger->lines('critical');
        self::assertNotSame([], array_filter($critical, static fn (string $line): bool => str_contains($line, 'ConformanceCommand') && str_contains($line, 'async')));
    }

    protected function runTask(Envelope $envelope): void
    {
        $this->settled = false;
        $this->wiring->task()($this->wiring->argument($envelope));
        $this->settled = true;
    }

    protected function runTaskWithFailingBoot(Envelope $envelope): void
    {
        FaultyKernel::$failAt = FaultyKernel::BUILD;
        FaultyKernel::init();

        do_action(WpMessengerHooks::hookFor('faulty'), $this->wiring->argument($envelope));
    }

    protected function hostQueue(): array
    {
        return $this->hostQueue->inner->getSent();
    }

    protected function failureTransport(): InMemoryTransport
    {
        return $this->failure->inner;
    }

    protected function retryStrategy(): RetryStrategyInterface
    {
        return $this->wiring->retry;
    }

    protected function failQueueWrites(): void
    {
        $this->hostQueue->fail = true;
        $this->failure->fail = true;
    }

    protected function originalWasSettled(): bool
    {
        return $this->settled;
    }

    protected function criticalLog(): array
    {
        return array_values(array_filter(
            explode("\n", (string) file_get_contents($this->log)),
            static fn (string $line): bool => str_contains($line, '.critical]'),
        ));
    }
}
