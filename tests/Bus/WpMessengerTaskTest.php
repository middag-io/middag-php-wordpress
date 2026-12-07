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
use Middag\Framework\Bus\Conformance\ConformanceCommandHandler;
use Middag\Framework\Bus\Context\UserContextStamp;
use Middag\WordPress\Bus\WpActionReceiver;
use Middag\WordPress\Bus\WpFailureTransport;
use Middag\WordPress\Bus\WpMessengerTask;
use Middag\WordPress\Exception\WordPressConfigurationException;
use Middag\WordPress\Exception\WpTransportException;
use Middag\WordPress\Tests\Bus\Fixture\BusWiring;
use Middag\WordPress\Tests\Bus\Fixture\RecordingWpdb;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\ErrorDetailsStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;
use WP_User;

/**
 * WP-010, rules 7 to 10: the task reads only its argument, runs Symfony's
 * Worker over one row and never rethrows a handler failure.
 *
 * @internal
 */
#[CoversClass(WpMessengerTask::class)]
#[CoversClass(WpActionReceiver::class)]
final class WpMessengerTaskTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $globals = [];

    protected function setUp(): void
    {
        $this->globals = ['get' => $_GET, 'post' => $_POST, 'request' => $_REQUEST, 'cookie' => $_COOKIE, 'server' => $_SERVER];
        $GLOBALS['__wp_test_userdata'] = [7 => new WP_User()];
    }

    protected function tearDown(): void
    {
        [$_GET, $_POST, $_REQUEST, $_COOKIE, $_SERVER] = [$this->globals['get'], $this->globals['post'], $this->globals['request'], $this->globals['cookie'], $this->globals['server']];
        unset($GLOBALS['__wp_test_userdata'], $GLOBALS['__wp_test_current_user'], $GLOBALS['__wp_test_set_user'], $GLOBALS['__wp_test_user_id']);
    }

    #[Test]
    public function ignoresPoisonedSuperglobals(): void
    {
        $wiring = new BusWiring();
        $argument = $wiring->argument(new Envelope(new ConformanceCommand('clean'), [new UserContextStamp(7)]));

        $poison = $wiring->argument(new Envelope(new ConformanceCommand('poison', ConformanceCommand::UNRECOVERABLE)));
        $_GET = ['transport' => 'async', 'body' => $poison['body'], 'headers' => $poison['headers'], 'user' => '1'];
        $_POST = ['transport' => 'async', 'body' => $poison['body'], 'headers' => $poison['headers'], 'user' => '1'];
        $_REQUEST = ['transport' => 'async', 'body' => $poison['body'], 'headers' => $poison['headers'], 'user' => '1'];
        $_COOKIE = ['wordpress_logged_in_x' => 'admin'];
        $_SERVER['HTTP_X_MESSAGE'] = (string) $poison['body'];
        $GLOBALS['__wp_test_user_id'] = 1;
        $GLOBALS['__wp_test_current_user'] = new WP_User();
        $GLOBALS['__wp_test_current_user']->ID = 1;

        $wiring->task()($argument);

        self::assertSame(['clean'], ConformanceCommandHandler::$handled, 'the task ran the argument it was given, nothing from the request');
        self::assertSame([], $wiring->failure->getSent());
        self::assertSame([7, 1], $GLOBALS['__wp_test_set_user'], 'the message ran as its stamped user, then the previous user came back');
    }

    #[Test]
    public function malformedArgumentIsKeptInTheFailureTableAndCompletes(): void
    {
        $wiring = new BusWiring();

        foreach ([[], ['transport' => 'async'], ['transport' => 'other', 'id' => 'a', 'body' => '{}', 'headers' => []], ['transport' => 'async', 'id' => 'a', 'body' => 1, 'headers' => []], ['transport' => 'async', 'id' => 'a', 'body' => '{}', 'headers' => ['type' => 1]]] as $argument) {
            $wiring->task()($argument);
        }

        $rows = $wiring->keptRows();
        self::assertCount(5, $rows, 'every malformed delivery reaches the failure table; none is dropped');
        self::assertSame(['?', 'async', 'other', 'async', 'async'], array_column($rows, 'transport'));
        self::assertStringContainsString('no host transport of this name', (string) json_decode((string) $rows[2]['headers'], true)[WpFailureTransport::UNDECODABLE_HEADER]);
        self::assertStringContainsString('malformed', (string) json_decode((string) $rows[3]['headers'], true)[WpFailureTransport::UNDECODABLE_HEADER]);
        self::assertSame('{}', $rows[2]['body'], 'a string body is kept verbatim');
        self::assertCount(5, $wiring->logger->lines('error'));
        self::assertSame([], ConformanceCommandHandler::$handled);
        self::assertStringNotContainsString('{}', implode("\n", $wiring->logger->lines('error')), 'no payload is logged');
    }

    #[Test]
    public function aDecodableDeliveryOfAnUnknownTransportIsKeptWithTheFailureStamps(): void
    {
        $wiring = new BusWiring();
        $argument = $wiring->argument(new Envelope(new ConformanceCommand('orphan'), [new DelayStamp(86_400_000), new RedeliveryStamp(3)]));
        $argument['transport'] = 'gone';

        $wiring->task()($argument);

        $rows = $wiring->keptRows();
        self::assertCount(1, $rows);
        self::assertSame('gone', $rows[0]['transport']);
        self::assertLessThanOrEqual(time(), $rows[0]['available_at'], 'no delay carried into the table: show, retry and remove see it at once');

        $envelope = $wiring->serializer->decode(['body' => $rows[0]['body'], 'headers' => json_decode((string) $rows[0]['headers'], true)]);
        self::assertSame('gone', $envelope->last(SentToFailureTransportStamp::class)?->getOriginalReceiverName());
        self::assertStringContainsString('no host transport', (string) $envelope->last(ErrorDetailsStamp::class)?->getExceptionMessage());
        self::assertSame(0, $envelope->last(RedeliveryStamp::class)?->getRetryCount(), 'no retry count inherited');
    }

    #[Test]
    public function aTaskWithoutTheTransportListOfThePassRefusesToBuild(): void
    {
        $wiring = new BusWiring();

        $this->expectException(WordPressConfigurationException::class);
        $this->expectExceptionMessage('WpMessengerPass did not run');

        new WpMessengerTask($wiring->factory, $wiring->serializer, $wiring->logger, null, $wiring->route());
    }

    #[Test]
    public function aMessageTheFailureTableRefusesStaysWithTheHost(): void
    {
        $wiring = new BusWiring(failureDb: new RecordingWpdb(refuse: true));

        $this->expectException(WpTransportException::class);

        $wiring->task()(['transport' => 'gone', 'id' => 'a', 'body' => '{}', 'headers' => []]);
    }

    #[Test]
    public function undecodableRowIsKeptInTheFailureTableAndCompletes(): void
    {
        $wiring = new BusWiring();
        $argument = $wiring->argument(new Envelope(new ConformanceCommand('x')));
        $argument['body'] = '{"value": "x", "secret": "s3cr3t"';

        $wiring->task()($argument);

        $errors = $wiring->logger->lines('error');
        self::assertCount(1, $errors);
        self::assertStringContainsString('async', $errors[0]);
        self::assertStringNotContainsString('s3cr3t', var_export($wiring->logger->records, true));
        self::assertSame([], ConformanceCommandHandler::$handled);

        $rows = $wiring->keptRows();
        self::assertCount(1, $rows, 'the undecodable row is kept, not removed');
        self::assertSame($argument['body'], $rows[0]['body'], 'verbatim');
        $headers = json_decode((string) $rows[0]['headers'], true);
        self::assertIsArray($headers);
        self::assertSame(ConformanceCommand::class, $headers['type']);
        self::assertStringStartsWith('undecodable', (string) $headers[WpFailureTransport::UNDECODABLE_HEADER]);
    }

    #[Test]
    public function handledAcks(): void
    {
        $wiring = new BusWiring();

        $wiring->task()($wiring->argument(new Envelope(new ConformanceCommand('ok'))));

        self::assertSame(['ok'], ConformanceCommandHandler::$handled);
        self::assertSame([], $wiring->failure->getSent());
        self::assertSame([], $wiring->hostQueue->get());
    }

    #[Test]
    public function recoverableIsResentWithDelayAndRedelivery(): void
    {
        $wiring = new BusWiring();

        $wiring->task()($wiring->argument(new Envelope(new ConformanceCommand('later', ConformanceCommand::RECOVERABLE))));

        $sent = $wiring->hostQueue->getSent();
        self::assertCount(1, $sent);
        self::assertSame(1, $sent[0]->last(RedeliveryStamp::class)?->getRetryCount());
        self::assertInstanceOf(DelayStamp::class, $sent[0]->last(DelayStamp::class));
    }

    #[Test]
    public function unrecoverableGoesToTheFailureTransport(): void
    {
        $wiring = new BusWiring();

        $wiring->task()($wiring->argument(new Envelope(new ConformanceCommand('doomed', ConformanceCommand::UNRECOVERABLE), [new UserContextStamp(7)])));

        $failed = $wiring->failure->getSent();
        self::assertCount(1, $failed);
        self::assertInstanceOf(ErrorDetailsStamp::class, $failed[0]->last(ErrorDetailsStamp::class));
        self::assertSame(7, $failed[0]->last(UserContextStamp::class)?->getUserId(), 'the user travels to the failure transport, as an int');
    }

    #[Test]
    public function spentRetriesGoToTheFailureTransport(): void
    {
        $wiring = new BusWiring();

        $wiring->task()($wiring->argument(new Envelope(new ConformanceCommand('spent', ConformanceCommand::FAIL), [new RedeliveryStamp(3)])));

        self::assertCount(1, $wiring->failure->getSent());
        self::assertSame([], $wiring->hostQueue->getSent());
    }

    #[Test]
    public function handlerFailureNeverRethrows(): void
    {
        $wiring = new BusWiring();

        foreach ([ConformanceCommand::FAIL, ConformanceCommand::RECOVERABLE, ConformanceCommand::UNRECOVERABLE] as $behavior) {
            $wiring->task()($wiring->argument(new Envelope(new ConformanceCommand($behavior, $behavior))));
        }

        self::assertSame([ConformanceCommand::FAIL, ConformanceCommand::RECOVERABLE, ConformanceCommand::UNRECOVERABLE], ConformanceCommandHandler::$handled);
        self::assertSame([], array_values(array_filter($wiring->logger->lines('critical'), static fn (string $line): bool => str_contains($line, 'the host keeps the message'))), 'the task rethrew nothing');
    }
}
