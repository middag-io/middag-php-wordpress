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
use Middag\Framework\Logging\RedactingLogger;
use Middag\Framework\Logging\Redactor\DefaultSecretRedactor;
use Middag\WordPress\Bus\WpMessengerHooks;
use Middag\WordPress\Exception\WpTransportException;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Tests\Bus\Fixture\BusWiring;
use Middag\WordPress\Tests\Bus\Fixture\RecordingLogger;
use Middag\WordPress\Tests\Bus\Fixture\SwitchableTransport;
use Middag\WordPress\Tests\Runtime\Fixture\FaultyKernel;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Retry\RetryStrategyInterface;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Throwable;

/**
 * WP-010, rule 10, through the framework's host task kit: the task never
 * rethrows but for a failed retry or failure send, and the messenger hook of a
 * plugin that did not boot rethrows on Action Scheduler with one critical
 * line per process. The host settles the original by completing the action,
 * which it does exactly when the task returns.
 *
 * @internal
 */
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

    /**
     * Action Scheduler writes the text of the exception in the log of the
     * action, a row that its screen shows.
     */
    #[Test]
    public function theHostReceivesAReferenceInPlaceOfTheText(): void
    {
        $this->failQueueWrites();
        $this->hostQueue->refusal = 'No answer from https://robot:s3cr3t@queue.example.test';

        try {
            $this->runTask(new Envelope(new ConformanceCommand('lost', ConformanceCommand::RECOVERABLE)));
            self::fail('The task must rethrow a failed retry send.');
        } catch (WpTransportException $wpTransportException) {
            self::assertMatchesRegularExpression('/^The retry or failure send of a message of transport async failed \(RuntimeException\)\. The detail is in the log, under the reference [0-9a-f]{12}\.$/D', $wpTransportException->getMessage());
            self::assertNotInstanceOf(Throwable::class, $wpTransportException->getPrevious());
        }

        $records = array_values(array_filter($this->wiring->logger->records, static fn (array $record): bool => $record['level'] === 'critical' && isset($record['context']['reference'])));
        self::assertCount(1, $records);
        self::assertStringContainsString($records[0]['context']['reference'], $wpTransportException->getMessage());
        self::assertArrayNotHasKey('exception', $records[0]['context'], 'a logger would write its raw text');

        // The logger of the container redacts the message (WP-009, rule 5).
        $inner = new RecordingLogger();
        (new RedactingLogger($inner, new DefaultSecretRedactor()))->critical($records[0]['message'], $records[0]['context']);
        self::assertStringContainsString('@queue.example.test', $inner->records[0]['message']);
        self::assertStringNotContainsString('s3cr3t', (string) json_encode($inner->records));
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
