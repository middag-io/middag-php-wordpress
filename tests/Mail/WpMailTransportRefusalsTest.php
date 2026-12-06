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

use Middag\WordPress\Mail\WpMailTransport;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Part\DataPart;

/**
 * WP-012 rule 6.
 *
 * @internal
 */
#[CoversClass(WpMailTransport::class)]
final class WpMailTransportRefusalsTest extends TestCase
{
    use MailStubState;

    #[Test]
    public function refusesInlinePartsBadAttachmentsAndForeignSender(): void
    {
        $cases = [
            'inline' => $this->email()->html('<img src="cid:logo">')->addPart((new DataPart('png', 'logo.png', 'image/png'))->asInline()),
            'unreadable' => $this->email()->attachFromPath('/no/such/file.pdf'),
            'traversal' => $this->email()->attachFromPath(__DIR__ . '/../Mail/Fixture/templates/emails/welcome.php'),
            'sender' => $this->email()->sender('bounce@example.com'),
            // wp_mail() keeps the last From line; the sender check reads the first.
            'two from' => $this->email()->from('shop@example.com', 'attacker@evil.test')->sender('shop@example.com'),
        ];

        foreach ($cases as $case => $email) {
            try {
                $this->transport()->send($email);
                self::fail($case . ' must be refused.');
            } catch (TransportException) {
                self::assertSame([], $this->sent(), $case);
            }
        }

        // A Sender equal to the From address is accepted.
        $this->transport()->send($this->email()->sender('shop@example.com'));
        self::assertCount(1, $this->sent());
    }

    /**
     * A sendmail -t delivery may take the return path or the recipients from
     * these headers, beyond the envelope.
     */
    #[Test]
    #[DataProvider('envelopeHeaders')]
    public function refusesAReturnPathOrResentHeader(string $name, string $value): void
    {
        $email = $this->email();
        $email->getHeaders()->addTextHeader($name, $value);

        try {
            $this->transport()->send($email);
            self::fail($name . ' must be refused.');
        } catch (TransportException $transportException) {
            self::assertStringContainsString($name, $transportException->getMessage());
            self::assertSame([], $this->sent());
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function envelopeHeaders(): iterable
    {
        yield 'Resent-To' => ['Resent-To', 'attacker@evil.test'];

        yield 'Resent-Cc' => ['Resent-Cc', 'attacker@evil.test'];

        yield 'Resent-Bcc' => ['Resent-Bcc', 'attacker@evil.test'];

        yield 'Resent-From' => ['Resent-From', 'attacker@evil.test'];

        yield 'Resent-Sender' => ['Resent-Sender', 'attacker@evil.test'];

        yield 'upper-case RESENT-TO' => ['RESENT-TO', 'attacker@evil.test'];
    }

    /**
     * A Return-Path equal to the From address passes the sender check, and
     * the header is still refused.
     */
    #[Test]
    #[DataProvider('returnPathNames')]
    public function refusesAReturnPathHeader(string $name): void
    {
        $email = $this->email();
        $email->getHeaders()->addPathHeader($name, 'shop@example.com');

        try {
            $this->transport()->send($email);
            self::fail($name . ' must be refused.');
        } catch (TransportException $transportException) {
            self::assertStringContainsString($name, $transportException->getMessage());
            self::assertSame([], $this->sent());
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function returnPathNames(): iterable
    {
        yield 'Return-Path' => ['Return-Path'];

        yield 'lower-case return-path' => ['return-path'];
    }

    /**
     * `wp_mail()` reads the From name up to the first `<` and strips every
     * `"`, so such a name would change the From address or the name.
     */
    #[Test]
    #[DataProvider('unparsableFromNames')]
    public function refusesAFromNameWpMailCannotParse(string $name): void
    {
        $email = (new Email())->from(new Address('shop@example.com', $name))->to('buyer@example.com')->subject('Hi')->text('Body');

        try {
            $this->transport()->send($email);
            self::fail('The From name must be refused.');
        } catch (TransportException $transportException) {
            self::assertStringContainsString('From display name', $transportException->getMessage());
            self::assertSame([], $this->sent());
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unparsableFromNames(): iterable
    {
        yield 'angle bracket' => ['Shop <attacker@evil.test'];

        yield 'closing angle bracket' => ['Shop > Store'];

        yield 'quote' => ['The "Shop"'];
    }
}
