<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Bus;

use Middag\Framework\Bus\Command\CommandSerializer;
use Middag\Framework\Bus\Conformance\ConformanceCommand;
use Middag\Framework\Bus\Conformance\ConformanceCommandHandler;
use Middag\Framework\Bus\Context\UserContextStamp;
use Middag\WordPress\Bus\WpFailureTable;
use Middag\WordPress\Bus\WpFailureTransport;
use Middag\WordPress\Bus\WpFailureTransportFactory;
use Middag\WordPress\Diagnostics\Enum\CheckStatus;
use Middag\WordPress\Diagnostics\FailureTableCheck;
use Middag\WordPress\Exception\WpTransportException;
use Middag\WordPress\Tests\Bus\Fixture\RecordingLogger;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Exception\RuntimeException as ConsoleRuntimeException;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Messenger\Command\FailedMessagesRetryCommand;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use wpdb;

/**
 * WP-010, rules 16, 17 and 22, on a real table: rows in id order, a claim
 * that one runner takes, the prefix resolved at each call.
 *
 * @internal
 */
final class WpFailureTransportTest extends TestCase
{
    private const string TABLE = 'failit_messenger_failures';

    private wpdb $wpdb;

    private RecordingLogger $logger;

    protected function setUp(): void
    {
        $this->wpdb = $GLOBALS['wpdb'];
        $this->logger = new RecordingLogger();
        $this->wpdb->query('DROP TABLE IF EXISTS ' . $this->wpdb->prefix . self::TABLE);

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta(WpFailureTable::createSql($this->wpdb, self::TABLE));
    }

    protected function tearDown(): void
    {
        $this->wpdb->query('DROP TABLE IF EXISTS ' . $this->wpdb->prefix . self::TABLE);
    }

    #[Test]
    public function dbDeltaCreatesTheTable(): void
    {
        $columns = $this->wpdb->get_col('SHOW COLUMNS FROM ' . $this->wpdb->prefix . self::TABLE);

        self::assertSame(['id', 'body', 'headers', 'transport', 'created_gmt', 'claim_token', 'claimed_until', 'available_at'], $columns);
        self::assertSame([], dbDelta(WpFailureTable::createSql($this->wpdb, self::TABLE), false), 'a second dbDelta() changes nothing');
    }

    #[Test]
    public function sendInsertsARow(): void
    {
        $sent = $this->transport()->send(new Envelope(new ConformanceCommand('failed'), [new SentToFailureTransportStamp('async'), new UserContextStamp(42)]));

        $row = $this->wpdb->get_row('SELECT * FROM ' . $this->wpdb->prefix . self::TABLE, ARRAY_A);
        self::assertIsArray($row);
        self::assertSame('async', $row['transport']);
        self::assertSame((string) $row['id'], $sent->last(TransportMessageIdStamp::class)?->getId());
        self::assertStringNotContainsString('O:', (string) $row['headers'], 'JSON, never a PHP serialization');
        self::assertSame(42, $this->transport()->find((int) $row['id'])?->last(UserContextStamp::class)?->getUserId(), 'the user keeps its type');
    }

    #[Test]
    public function allAndFind(): void
    {
        $transport = $this->transport();
        $transport->send(new Envelope(new ConformanceCommand('a')));
        $transport->send(new Envelope(new ConformanceCommand('b'), [new UserContextStamp('550e8400-e29b-41d4-a716-446655440000')]));

        $all = [...$transport->all()];
        self::assertSame(['a', 'b'], array_map(static fn (Envelope $envelope): string => $envelope->getMessage()->value, $all));
        self::assertCount(1, [...$transport->all(1)]);

        $second = $transport->find($all[1]->last(TransportMessageIdStamp::class)?->getId());
        self::assertSame('550e8400-e29b-41d4-a716-446655440000', $second?->last(UserContextStamp::class)?->getUserId());
        self::assertNull($transport->find(999_999));
        self::assertNull($transport->find('1 OR 1=1'));

        $transport->reject($all[0]);
        self::assertCount(1, [...$transport->all()]);
    }

    #[Test]
    public function skipsAnUndecodableRowAndLogs(): void
    {
        $this->wpdb->insert($this->wpdb->prefix . self::TABLE, ['body' => '{"secret":"s3cr3t"', 'headers' => '{"type":"Nope"}', 'transport' => 'async', 'created_gmt' => gmdate('Y-m-d H:i:s')]);
        $transport = $this->transport();
        $transport->send(new Envelope(new ConformanceCommand('good')));

        self::assertSame(['good'], array_map(static fn (Envelope $envelope): string => $envelope->getMessage()->value, [...$transport->all()]));
        self::assertCount(1, $this->logger->lines('error'));
        self::assertStringNotContainsString('s3cr3t', var_export($this->logger->records, true));
    }

    #[Test]
    public function resolvesThePrefixAtCallTime(): void
    {
        $transport = $this->transport();
        $prefix = $this->wpdb->prefix;
        $this->wpdb->prefix = 'wp_9_';
        $this->wpdb->suppress_errors(true);

        try {
            $this->transport()->send(new Envelope(new ConformanceCommand('x')));
            self::fail('The site prefix of the call names another table, which does not exist.');
        } catch (WpTransportException) {
            $this->addToAssertionCount(1);
        } finally {
            $this->wpdb->prefix = $prefix;
            $this->wpdb->suppress_errors(false);
        }

        $transport->send(new Envelope(new ConformanceCommand('y')));
        self::assertCount(1, [...$transport->all()]);
    }

    #[Test]
    public function missingTableThrows(): void
    {
        $this->wpdb->query('DROP TABLE ' . $this->wpdb->prefix . self::TABLE);
        $this->wpdb->suppress_errors(true);

        try {
            $this->expectException(WpTransportException::class);
            $this->transport()->send(new Envelope(new ConformanceCommand('lost')));
        } finally {
            $this->wpdb->suppress_errors(false);
        }
    }

    #[Test]
    public function aClaimedRowIsNotRunByASecondRunner(): void
    {
        $this->transport()->send(new Envelope(new ConformanceCommand('once')));
        $id = (int) $this->wpdb->get_var('SELECT id FROM ' . $this->wpdb->prefix . self::TABLE);

        // Two runners, each with the transport its factory gives the failure
        // transport locator, which every messenger:failed command reads.
        $first = $this->fromTheFactory();
        $second = $this->fromTheFactory();

        $taken = $first->find($id);
        self::assertInstanceOf(Envelope::class, $taken);
        self::assertNull($second->find($id), 'a second retry of the same id never gets a claimed row');
        self::assertSame([], [...$second->all()], 'a retry of every message skips it');
        self::assertSame([], [...$second->get()]);
        self::assertInstanceOf(Envelope::class, $first->find($id), 'the runner that holds it reads it again');
        self::assertCount(1, [...$first->all()]);
        self::assertSame(0, $second->getMessageCount(), 'the count leaves out a row another runner holds, as all() does');
        self::assertSame(1, $first->getMessageCount(), 'the runner that holds it counts it');

        // The claim of the first runner settles it: the row is deleted under its token.
        $first->ack($taken);
        self::assertSame('0', $this->wpdb->get_var('SELECT COUNT(*) FROM ' . $this->wpdb->prefix . self::TABLE));
    }

    #[Test]
    public function symfonysRetryCommandRunsAMessageAnotherRunnerHoldsOnce(): void
    {
        ConformanceCommandHandler::reset();
        $this->transport()->send(new Envelope(new ConformanceCommand('retried'), [new SentToFailureTransportStamp('async')]));
        $id = (string) $this->wpdb->get_var('SELECT id FROM ' . $this->wpdb->prefix . self::TABLE);

        // A first runner holds the row, as a retry in another process does.
        $holder = $this->fromTheFactory();
        self::assertInstanceOf(Envelope::class, $holder->find($id));

        // A second runner: Symfony's own command over the failure transport
        // locator, which holds the factory's transport.
        try {
            (new CommandTester($this->retryCommand()))->execute(['id' => [$id], '--force' => true], ['interactive' => false]);
            self::fail('The second retry must not find a row another runner holds.');
        } catch (ConsoleRuntimeException $consoleRuntimeException) {
            self::assertStringContainsString('was not found', $consoleRuntimeException->getMessage());
        }

        self::assertSame([], ConformanceCommandHandler::$handled, 'the handler did not run twice');

        // The first runner died: once its claim expires, one retry runs it.
        $later = new WpFailureTransport($this->wpdb, self::TABLE, new CommandSerializer(), $this->logger, static fn (): int => time() + WpFailureTransport::CLAIM_SECONDS + 1);
        $third = new CommandTester($this->retryCommand($later));
        self::assertSame(0, $third->execute(['id' => [$id], '--force' => true], ['interactive' => false]));
        self::assertSame(['retried'], ConformanceCommandHandler::$handled, 'once the claim expired, one retry runs it');
        self::assertSame('0', $this->wpdb->get_var('SELECT COUNT(*) FROM ' . $this->wpdb->prefix . self::TABLE), 'and deletes the row under its claim');
    }

    #[Test]
    public function theClaimsOfAListingAreReleasedWhenItEnds(): void
    {
        $this->transport()->send(new Envelope(new ConformanceCommand('listed')));
        $show = $this->fromTheFactory();
        self::assertCount(1, [...$show->all()]);
        self::assertSame([], [...$this->fromTheFactory()->all()], 'held while the listing runs');

        unset($show);

        self::assertCount(1, [...$this->fromTheFactory()->all()], 'a show that only listed leaves the row free for a retry');
    }

    #[Test]
    public function workThatAsksForMoreTimeKeepsItsClaim(): void
    {
        $this->transport()->send(new Envelope(new ConformanceCommand('long')));
        $id = (int) $this->wpdb->get_var('SELECT id FROM ' . $this->wpdb->prefix . self::TABLE);
        $owner = $this->transport();
        $held = $owner->find($id);
        self::assertInstanceOf(Envelope::class, $held);

        $owner->keepalive($held, 900);
        $owner->keepalive($held, 10);
        $this->transport()->keepalive($held, 9000);

        self::assertNull($this->transportIn(WpFailureTransport::CLAIM_SECONDS + 1)->find($id), 'the claim lasts past its five minutes');
        self::assertInstanceOf(Envelope::class, $this->transportIn(905)->find($id), 'and ends when the time asked for ends; only the owner moves it');
    }

    #[Test]
    public function anExpiredClaimIsTakenAgainAndTheOldOwnerDeletesNothing(): void
    {
        $this->transport()->send(new Envelope(new ConformanceCommand('stuck')));
        $id = (int) $this->wpdb->get_var('SELECT id FROM ' . $this->wpdb->prefix . self::TABLE);
        $dead = $this->transport();
        $stale = $dead->find($id);
        self::assertInstanceOf(Envelope::class, $stale);

        $later = new WpFailureTransport($this->wpdb, self::TABLE, new CommandSerializer(), $this->logger, static fn (): int => time() + WpFailureTransport::CLAIM_SECONDS + 1);
        $retaken = $later->find($id);
        self::assertInstanceOf(Envelope::class, $retaken, 'a runner that died leaves the row to the next one after the claim expires');
        self::assertNull($dead->find($id), 'the old owner no longer holds it and cannot read it again');

        $dead->ack($stale);
        self::assertSame('1', $this->wpdb->get_var('SELECT COUNT(*) FROM ' . $this->wpdb->prefix . self::TABLE), 'the old owner lost its claim and deletes nothing');
        $later->ack($retaken);
        self::assertSame('0', $this->wpdb->get_var('SELECT COUNT(*) FROM ' . $this->wpdb->prefix . self::TABLE));
    }

    #[Test]
    public function aDelayedRetryWaitsForItsTime(): void
    {
        $now = time();
        $transport = new WpFailureTransport($this->wpdb, self::TABLE, new CommandSerializer(), $this->logger, static fn (): int => $now);
        $sent = $transport->send(new Envelope(new ConformanceCommand('later'), [new DelayStamp(90_500)]));
        $id = (int) $sent->last(TransportMessageIdStamp::class)?->getId();

        self::assertSame((string) ($now + 91), $this->wpdb->get_var('SELECT available_at FROM ' . $this->wpdb->prefix . self::TABLE), 'the delay is rounded up to the second');
        self::assertSame([], [...$transport->get()], 'a retry that failed again is not available at once');
        self::assertSame([], [...$transport->all()]);
        self::assertInstanceOf(Envelope::class, $transport->find($id), 'find() reads any row by id');

        $later = new WpFailureTransport($this->wpdb, self::TABLE, new CommandSerializer(), $this->logger, static fn (): int => $now + 91 + WpFailureTransport::CLAIM_SECONDS);
        self::assertCount(1, [...$later->get()], 'available once its time passed');
    }

    #[Test]
    public function anUndecodableDeliveryIsKeptVerbatim(): void
    {
        $this->transport()->keepUndecodable('{"secret":"s3cr3t"', ['type' => 'Gone\Command', 'X-Message-Stamp-x' => '[]', 'bad' => 1], 'async', 'undecodable (JsonException)');

        $row = $this->wpdb->get_row('SELECT body, headers, transport FROM ' . $this->wpdb->prefix . self::TABLE, ARRAY_A);
        self::assertIsArray($row);
        self::assertSame('{"secret":"s3cr3t"', $row['body']);
        self::assertSame('async', $row['transport']);
        self::assertSame(['type' => 'Gone\Command', 'X-Message-Stamp-x' => '[]', WpFailureTransport::UNDECODABLE_HEADER => 'undecodable (JsonException)'], json_decode((string) $row['headers'], true));
        self::assertSame([], [...$this->transport()->all()], "Symfony's commands skip it");
        self::assertStringNotContainsString('s3cr3t', var_export($this->logger->records, true));
    }

    #[Test]
    public function reportsAMissingTable(): void
    {
        self::assertSame(CheckStatus::Pass, (new FailureTableCheck($this->wpdb, self::TABLE))->run()->status);

        $this->wpdb->query('DROP TABLE ' . $this->wpdb->prefix . self::TABLE);
        $result = (new FailureTableCheck($this->wpdb, self::TABLE))->run();

        self::assertSame(CheckStatus::Fail, $result->status);
        self::assertStringContainsString($this->wpdb->prefix . self::TABLE, $result->message);
    }

    private function retryCommand(?WpFailureTransport $failure = null): FailedMessagesRetryCommand
    {
        $failure ??= $this->fromTheFactory();
        $bus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([ConformanceCommand::class => [new ConformanceCommandHandler()]]))]);

        return new FailedMessagesRetryCommand('failed', new ServiceLocator(['failed' => static fn (): WpFailureTransport => $failure]), $bus, new EventDispatcher(), $this->logger);
    }

    private function fromTheFactory(): WpFailureTransport
    {
        $wpdb = $this->wpdb;
        $transport = (new WpFailureTransportFactory(static fn (): wpdb => $wpdb, $this->logger))
            ->createTransport('wp-failure://default?table=' . self::TABLE, ['transport_name' => 'failed'], new CommandSerializer());
        self::assertInstanceOf(WpFailureTransport::class, $transport);

        return $transport;
    }

    private function transport(): WpFailureTransport
    {
        return new WpFailureTransport($this->wpdb, self::TABLE, new CommandSerializer(), $this->logger);
    }

    /** The transport of another process, so many seconds later. */
    private function transportIn(int $seconds): WpFailureTransport
    {
        return new WpFailureTransport($this->wpdb, self::TABLE, new CommandSerializer(), $this->logger, static fn (): int => time() + $seconds);
    }
}
