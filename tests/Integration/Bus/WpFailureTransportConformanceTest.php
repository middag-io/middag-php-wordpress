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
use Middag\Framework\Bus\Conformance\DurableFailureTransportConformanceTestCase;
use Middag\Framework\Bus\Transport\DurableFailureTransportFactoryInterface;
use Middag\WordPress\Bus\WpFailureTable;
use Middag\WordPress\Bus\WpFailureTransport;
use Middag\WordPress\Bus\WpFailureTransportFactory;
use Middag\WordPress\Tests\Bus\Fixture\RecordingLogger;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\Messenger\Transport\Receiver\ListableReceiverInterface;
use Symfony\Component\Messenger\Transport\Receiver\MessageCountAwareInterface;
use Symfony\Component\Messenger\Transport\TransportInterface;
use wpdb;

/**
 * The framework's durable failure transport kit over the failure table, on a
 * real database: a new transport over the same table is another process.
 *
 * @internal
 */
#[CoversClass(WpFailureTransport::class)]
#[CoversClass(WpFailureTransportFactory::class)]
final class WpFailureTransportConformanceTest extends DurableFailureTransportConformanceTestCase
{
    private const string TABLE = 'durableit_messenger_failures';

    protected function setUp(): void
    {
        $this->wpdb()->query('DROP TABLE IF EXISTS ' . $this->wpdb()->prefix . self::TABLE);

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta(WpFailureTable::createSql($this->wpdb(), self::TABLE));
    }

    protected function tearDown(): void
    {
        $this->wpdb()->query('DROP TABLE IF EXISTS ' . $this->wpdb()->prefix . self::TABLE);
    }

    protected function createFailureTransport(): ListableReceiverInterface&MessageCountAwareInterface&TransportInterface
    {
        return $this->reopenFailureTransport();
    }

    protected function reopenFailureTransport(): ListableReceiverInterface&MessageCountAwareInterface&TransportInterface
    {
        return new WpFailureTransport($this->wpdb(), self::TABLE, new CommandSerializer(), new RecordingLogger());
    }

    protected function createFactory(): DurableFailureTransportFactoryInterface
    {
        return new WpFailureTransportFactory(fn (): wpdb => $this->wpdb(), new RecordingLogger());
    }

    protected function dsn(): string
    {
        return WpFailureTransportFactory::SCHEME . 'default?table=' . self::TABLE;
    }

    private function wpdb(): wpdb
    {
        $wpdb = $GLOBALS['wpdb'];
        \assert($wpdb instanceof wpdb);

        return $wpdb;
    }
}
