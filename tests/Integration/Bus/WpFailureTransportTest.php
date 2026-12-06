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
use Middag\Framework\Bus\Context\UserContextStamp;
use Middag\WordPress\Bus\WpFailureTable;
use Middag\WordPress\Bus\WpFailureTransport;
use Middag\WordPress\Diagnostics\Enum\CheckStatus;
use Middag\WordPress\Diagnostics\FailureTableCheck;
use Middag\WordPress\Exception\WpTransportException;
use Middag\WordPress\Tests\Bus\Fixture\RecordingLogger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use wpdb;

/**
 * WP-010, rules 16, 17 and 22, on a real table: rows in id order, a claim
 * that one runner takes, the prefix resolved at each call.
 *
 * @internal
 */
#[CoversClass(WpFailureTransport::class)]
#[CoversClass(WpFailureTable::class)]
#[CoversClass(FailureTableCheck::class)]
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

        self::assertSame(['id', 'body', 'headers', 'transport', 'created_gmt', 'claim_token', 'claimed_until'], $columns);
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
        $first = $this->transport()->claiming();
        $second = $this->transport()->claiming();

        $taken = $first->find($id);
        self::assertInstanceOf(Envelope::class, $taken);
        self::assertNull($second->find($id), 'a second runner never gets a claimed row');
        self::assertSame([], [...$second->all()]);
        self::assertSame([], [...$second->get()]);
        self::assertCount(1, [...$this->transport()->all()], 'a listing that only shows still sees it');

        // The claim of the first runner settles it: the row is deleted under its token.
        $first->ack($taken);
        self::assertSame('0', $this->wpdb->get_var('SELECT COUNT(*) FROM ' . $this->wpdb->prefix . self::TABLE));
    }

    #[Test]
    public function anExpiredClaimIsTakenAgainAndTheOldOwnerDeletesNothing(): void
    {
        $this->transport()->send(new Envelope(new ConformanceCommand('stuck')));
        $id = (int) $this->wpdb->get_var('SELECT id FROM ' . $this->wpdb->prefix . self::TABLE);
        $dead = $this->transport()->claiming();
        $stale = $dead->find($id);
        self::assertInstanceOf(Envelope::class, $stale);

        $later = new WpFailureTransport($this->wpdb, self::TABLE, new CommandSerializer(), $this->logger, true, static fn (): int => time() + WpFailureTransport::CLAIM_SECONDS + 1);
        $retaken = $later->find($id);
        self::assertInstanceOf(Envelope::class, $retaken, 'a runner that died leaves the row to the next one after the claim expires');

        $dead->ack($stale);
        self::assertSame('1', $this->wpdb->get_var('SELECT COUNT(*) FROM ' . $this->wpdb->prefix . self::TABLE), 'the old owner lost its claim and deletes nothing');
        $later->ack($retaken);
        self::assertSame('0', $this->wpdb->get_var('SELECT COUNT(*) FROM ' . $this->wpdb->prefix . self::TABLE));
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

    private function transport(): WpFailureTransport
    {
        return new WpFailureTransport($this->wpdb, self::TABLE, new CommandSerializer(), $this->logger);
    }
}
