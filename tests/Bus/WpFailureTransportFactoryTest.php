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

use Middag\Framework\Bus\Command\CommandSerializer;
use Middag\WordPress\Bus\WpFailureTable;
use Middag\WordPress\Bus\WpFailureTransport;
use Middag\WordPress\Bus\WpFailureTransportFactory;
use Middag\WordPress\Exception\WordPressConfigurationException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use wpdb;

/**
 * WP-010, rules 15 and 17.
 *
 * @internal
 */
#[CoversClass(WpFailureTransportFactory::class)]
#[CoversClass(WpFailureTable::class)]
final class WpFailureTransportFactoryTest extends TestCase
{
    #[Test]
    public function validatesTheTable(): void
    {
        $factory = new WpFailureTransportFactory(static fn (): wpdb => new wpdb(), new NullLogger());

        self::assertTrue($factory->supports('wp-failure://default?table=acme_messenger_failures', []));
        self::assertInstanceOf(WpFailureTransport::class, $factory->createTransport('wp-failure://default?table=acme_messenger_failures', ['transport_name' => 'failed'], new CommandSerializer()));

        $refused = [
            ['wp-failure://default', ['transport_name' => 'failed']],
            ['wp-failure://default?table=', ['transport_name' => 'failed']],
            ['wp-failure://default?table=Acme', ['transport_name' => 'failed']],
            ['wp-failure://default?table=acme;drop', ['transport_name' => 'failed']],
            ['wp-failure://default?table=acme`x', ['transport_name' => 'failed']],
            ['wp-failure://default?table=1acme', ['transport_name' => 'failed']],
            ['wp-failure://default?table=options', ['transport_name' => 'failed']],
            ['wp-failure://default?table=acme_failed', ['transport_name' => 'failed']],
            ['wp-failure://default?table=' . str_repeat('a', 42), ['transport_name' => 'failed']],
            ['wp-failure://default?table=acme_messenger_failures&other=1', ['transport_name' => 'failed']],
            ['wp-failure://other?table=acme_messenger_failures', ['transport_name' => 'failed']],
            ['wp-failure://default?table=acme_messenger_failures', []],
            ['wp-failure://default?table=acme_messenger_failures', ['transport_name' => 'failed', 'auto_setup' => false]],
        ];

        foreach ($refused as [$dsn, $options]) {
            try {
                $factory->createTransport($dsn, $options, new CommandSerializer());
                self::fail($dsn . ' ' . json_encode($options) . ' must be refused');
            } catch (WordPressConfigurationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function createSqlIsDbDeltaFormatted(): void
    {
        $sql = WpFailureTable::createSql(new wpdb(), 'acme_messenger_failures');

        self::assertStringStartsWith("CREATE TABLE wp_acme_messenger_failures (\n", $sql);
        self::assertStringContainsString("  PRIMARY KEY  (id),\n", $sql, 'dbDelta() needs two spaces after PRIMARY KEY');
        self::assertStringContainsString("  claim_token varchar(32) NOT NULL DEFAULT '',\n", $sql);
        self::assertStringContainsString("  available_at bigint(20) unsigned NOT NULL DEFAULT 0,\n", $sql);
        self::assertStringContainsString("  KEY created_gmt (created_gmt),\n", $sql);
        self::assertStringContainsString("  KEY available_at (available_at)\n", $sql);

        foreach (explode("\n", $sql) as $line) {
            self::assertLessThanOrEqual(1, substr_count($line, ','), 'one column or key per line: ' . $line);
        }
    }
}
