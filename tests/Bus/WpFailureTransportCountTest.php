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
use Middag\Framework\Bus\Conformance\ConformanceCommand;
use Middag\WordPress\Bus\WpFailureTransport;
use Middag\WordPress\Bus\WpFailureTransportFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Messenger\Envelope;
use wpdb;

/**
 * WP-010, rule 16: the count of the failure transport is the rows `all()` can
 * read, available and free or claimed by this instance. The real table runs
 * the same transport in the integration suite.
 *
 * @internal
 */
#[CoversClass(WpFailureTransport::class)]
#[CoversClass(WpFailureTransportFactory::class)]
final class WpFailureTransportCountTest extends TestCase
{
    private const int NOW = 1_700_000_000;

    #[Test]
    public function theCountReadsTheAvailableFreeRows(): void
    {
        $wpdb = new wpdb();
        $wpdb->mock_var = '3';

        self::assertSame(3, $this->transport($wpdb)->getMessageCount());

        $query = (string) $this->lastQuery($wpdb, 'get_var');
        self::assertStringContainsString('SELECT COUNT(id) FROM wp_acme_messenger_failures WHERE available_at <= ' . self::NOW . ' AND (claimed_until < ' . self::NOW . ')', $query);
        self::assertStringNotContainsString('claim_token', $query);
    }

    #[Test]
    public function theCountKeepsTheRowsThisInstanceHolds(): void
    {
        $encoded = (new CommandSerializer())->encode(new Envelope(new ConformanceCommand('held')));
        // The transport releases its claim when it ends, through suppress_errors(), which the stub lacks.
        $wpdb = new class extends wpdb {
            public function suppress_errors($suppress = true): bool
            {
                return false;
            }
        };
        $wpdb->mock_row = ['id' => '5', 'body' => $encoded['body'], 'headers' => json_encode($encoded['headers'] ?? [], JSON_THROW_ON_ERROR)];
        $transport = $this->transport($wpdb);

        self::assertInstanceOf(Envelope::class, $transport->find(5), 'the transport claims the row it finds');

        $wpdb->mock_var = '1';
        self::assertSame(1, $transport->getMessageCount());
        self::assertMatchesRegularExpression("/AND \\(claimed_until < \\d+ OR claim_token IN \\('[0-9a-f]{32}'\\)\\)/", (string) $this->lastQuery($wpdb, 'get_var'));
    }

    #[Test]
    public function theFactoryDeclaresItsDurableScheme(): void
    {
        self::assertSame(WpFailureTransportFactory::SCHEME, WpFailureTransportFactory::durableScheme());
    }

    private function transport(wpdb $wpdb): WpFailureTransport
    {
        return new WpFailureTransport($wpdb, 'acme_messenger_failures', new CommandSerializer(), new NullLogger(), static fn (): int => self::NOW);
    }

    private function lastQuery(wpdb $wpdb, string $method): ?string
    {
        foreach (array_reverse($wpdb->calls) as $call) {
            if ($call['method'] === $method) {
                return $call['args'][0];
            }
        }

        return null;
    }
}
