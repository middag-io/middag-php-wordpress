<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Bus;

use Closure;
use Middag\Framework\Bus\Command\CommandSerializer;
use Middag\Framework\Bus\Conformance\ConformanceCommand;
use Middag\WordPress\Bus\WpFailureTransport;
use Middag\WordPress\Bus\WpFailureTransportFactory;
use Middag\WordPress\Exception\WpTransportException;
use Middag\WordPress\Tests\Bus\Fixture\RecordingLogger;
use PHPUnit\Framework\Attributes\DataProvider;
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

    /**
     * Each statement in turn is the one that the database refuses.
     *
     * @param Closure(WpFailureTransport): mixed $ask
     */
    #[Test]
    #[DataProvider('statements')]
    public function aTableOutOfReachIsAnErrorAndNotAnEmptyOne(string $statement, Closure $ask): void
    {
        $wpdb = $this->refusing($statement);
        $transport = $this->transport($wpdb);

        try {
            $ask($transport);
            self::fail('Nobody was told that the table did not answer.');
        } catch (WpTransportException $exception) {
            self::assertStringContainsString('did not answer', $exception->getMessage());
            self::assertSame("Duplicate entry for key 'email'", $exception->getPrevious()?->getMessage(), 'the cause has no value of a row');
        }
    }

    /** @return iterable<string, array{string, Closure(WpFailureTransport): mixed}> */
    public static function statements(): iterable
    {
        yield 'the count' => ['SELECT COUNT(id)', static fn (WpFailureTransport $transport): int => $transport->getMessageCount()];

        yield 'the list' => ['SELECT id FROM wp_acme_messenger_failures WHERE available_at', static fn (WpFailureTransport $transport): iterable => $transport->all()];

        yield 'the claim' => ['SET claim_token =', static fn (WpFailureTransport $transport): ?Envelope => $transport->find(5)];

        yield 'the row' => ['SELECT id, body, headers', static fn (WpFailureTransport $transport): ?Envelope => $transport->find(5)];

        yield 'a claim read again' => ['AND claim_token = %s AND claimed_until >=', static function (WpFailureTransport $transport): Envelope {
            self::assertInstanceOf(Envelope::class, $transport->find(5));

            return $transport->find(5);
        }];
    }

    #[Test]
    public function moreTimeThatTheTableRefusesIsToldAndTheWorkGoesOn(): void
    {
        $logger = new RecordingLogger();
        $transport = new WpFailureTransport($this->refusing('SET claimed_until ='), 'acme_messenger_failures', new CommandSerializer(), $logger, static fn (): int => self::NOW);
        $envelope = $transport->find(5);
        self::assertInstanceOf(Envelope::class, $envelope);

        $transport->keepalive($envelope, 900);

        self::assertCount(1, $logger->lines('warning'));
        self::assertStringContainsString('may run twice', $logger->lines('warning')[0]);
    }

    #[Test]
    public function theFactoryDeclaresItsDurableScheme(): void
    {
        self::assertSame(WpFailureTransportFactory::SCHEME, WpFailureTransportFactory::durableScheme());
    }

    /** A database with one message, that refuses the statements with this text. */
    private function refusing(string $statement): wpdb
    {
        $encoded = (new CommandSerializer())->encode(new Envelope(new ConformanceCommand('held')));
        $wpdb = new class($statement) extends wpdb {
            public function __construct(private readonly string $statement) {}

            public function suppress_errors($suppress = true): bool
            {
                return false;
            }

            public function prepare(string $query, mixed ...$args): string
            {
                // The text that the case looks for, before the values are in it.
                return (str_contains($query, $this->statement) ? '/* refused */ ' : '') . parent::prepare($query, ...$args);
            }

            public function query(string $query): bool|int
            {
                if ($this->answers($query, $answer)) {
                    return $answer;
                }

                $answer = parent::query($query);

                return $this->said($query) ? false : $answer;
            }

            public function get_var($query = null, $x = 0, $y = 0): ?string
            {
                $answer = parent::get_var($query, $x, $y);

                return $this->said((string) $query) ? null : $answer;
            }

            public function get_col($query = null, $x = 0): array
            {
                $answer = parent::get_col($query, $x);

                return $this->said((string) $query) ? [] : $answer;
            }

            public function get_row($query = null, $output = 'OBJECT', $y = 0): mixed
            {
                $answer = parent::get_row($query, $output, $y);

                return $this->said((string) $query) ? null : $answer;
            }

            private function said(string $query): bool
            {
                $refused = str_starts_with($query, '/* refused */');
                $this->last_error = $refused ? "Duplicate entry 'ada' for key 'email'" : '';

                return $refused;
            }
        };
        $wpdb->mock_var = '5';
        $wpdb->mock_row = ['id' => '5', 'body' => $encoded['body'], 'headers' => json_encode($encoded['headers'] ?? [], JSON_THROW_ON_ERROR)];

        return $wpdb;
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
