<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Mail;

use Middag\WordPress\Config\WpConfigResolver;
use Middag\WordPress\Mail\WpSafeDestinationTransport;
use Middag\WordPress\Tests\Bus\Fixture\RecordingLogger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;

/**
 * @internal
 */
final class WpSafeDestinationTransportTest extends TestCase
{
    /** @var list<array{RawMessage, null|Envelope}> */
    private array $sent = [];

    private RecordingLogger $logger;

    protected function setUp(): void
    {
        $this->logger = new RecordingLogger();
        unset($GLOBALS['__wp_test_options']['acme_mail_safe_address']);
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__wp_test_options']['acme_mail_safe_address']);
    }

    #[Test]
    #[DataProvider('productions')]
    public function inProductionTheMessageGoesOnAsItIs(?string $environment): void
    {
        $GLOBALS['__wp_test_options']['acme_mail_safe_address'] = 'team@example.org';
        $email = $this->email();
        $this->transport($environment)->send($email);

        self::assertSame([[$email, null]], $this->sent);
    }

    /**
     * @return iterable<string, array{null|string}>
     */
    public static function productions(): iterable
    {
        yield 'production' => ['production'];

        yield 'nobody says' => [null];
    }

    #[Test]
    #[DataProvider('others')]
    public function outOfProductionOnlyTheTeamReceives(string $environment): void
    {
        $GLOBALS['__wp_test_options']['acme_mail_safe_address'] = 'team@example.org';
        $email = $this->email();
        $this->transport($environment)->send($email, new Envelope(new Address('from@example.org'), [new Address('customer@example.org')]));

        self::assertCount(1, $this->sent);
        [$message, $envelope] = $this->sent[0];
        self::assertInstanceOf(Email::class, $message);
        self::assertInstanceOf(Envelope::class, $envelope);
        self::assertStringNotContainsString('customer', $message->toString());
        self::assertSame([[], []], [$message->getCc(), $message->getBcc()], 'toString() leaves the Bcc out, and a transport reads it');
        self::assertSame(['team@example.org'], array_map(static fn (Address $address): string => $address->getAddress(), $envelope->getRecipients()));
        self::assertSame(['team@example.org'], array_map(static fn (Address $address): string => $address->getAddress(), $message->getTo()));
        self::assertSame('customer@example.org', $email->getTo()[0]->getAddress(), 'the message of the caller is not changed');
    }

    #[Test]
    #[DataProvider('others')]
    public function withoutAnAddressOfTheTeamNothingIsSentAndTheLogSaysIt(string $environment): void
    {
        foreach (['', 'not an address'] as $index => $address) {
            $GLOBALS['__wp_test_options']['acme_mail_safe_address'] = $address;

            self::assertNull($this->transport($environment)->send($this->email()));
            self::assertCount($index + 1, $this->logger->lines('warning'));
            self::assertSame($environment, $this->logger->records[$index]['context']['marked_as'] ?? null);
        }

        self::assertSame([], $this->sent);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function others(): iterable
    {
        yield 'staging' => ['staging'];

        yield 'development' => ['development'];

        yield 'local' => ['local'];
    }

    #[Test]
    public function aMessageWhoseRecipientsCannotBeChangedIsNotSent(): void
    {
        $GLOBALS['__wp_test_options']['acme_mail_safe_address'] = 'team@example.org';

        self::assertNull($this->transport('staging')->send(new RawMessage('To: customer@example.org'), new Envelope(new Address('from@example.org'), [new Address('customer@example.org')])));

        self::assertSame([], $this->sent);
        self::assertStringContainsString('not an Email', $this->logger->lines('warning')[0]);
    }

    #[Test]
    public function theAddressOfTheTeamMayHaveAName(): void
    {
        $GLOBALS['__wp_test_options']['acme_mail_safe_address'] = 'Team <team@example.org>';
        $this->transport('staging')->send($this->email());

        self::assertCount(1, $this->sent);
        self::assertSame('team@example.org', $this->sent[0][1]?->getRecipients()[0]->getAddress());
    }

    private function email(): Email
    {
        return (new Email())->from('from@example.org')->to('customer@example.org')->cc('customer-2@example.org')->bcc('customer-3@example.org')->subject('Hello')->text('Text');
    }

    private function transport(?string $environment): WpSafeDestinationTransport
    {
        $inner = new class($this->sent) implements TransportInterface {
            /**
             * @param list<array{RawMessage, null|Envelope}> $sent
             */
            public function __construct(private array &$sent) {}

            public function __toString(): string
            {
                return 'recording://';
            }

            public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
            {
                $this->sent[] = [$message, $envelope];

                return null;
            }
        };

        return new WpSafeDestinationTransport($inner, new WpConfigResolver('ACME_', 'acme_'), $this->logger, static fn (): ?string => $environment);
    }
}
