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
use ReflectionProperty;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Header\AbstractHeader;
use Symfony\Component\Mime\Header\UnstructuredHeader;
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

    /**
     * Symfony accepts a `:` in a header name, and `wp_mail()` splits each line
     * on its first `:`, so `Bcc:x` would add a Bcc recipient, `From:x` would
     * replace the sender and `Resent-To` behind a prefix would pass the
     * Resent check. Every name outside letters, digits and hyphens is refused
     * before `wp_mail()`.
     */
    #[Test]
    #[DataProvider('smuggledHeaderNames')]
    public function refusesAHeaderNameWpMailWouldSplit(string $name, string $value): void
    {
        $email = $this->email();
        $header = new UnstructuredHeader('X-Placeholder', $value);
        // Symfony refuses some of these names itself; the transport must not rest on that.
        (new ReflectionProperty(AbstractHeader::class, 'name'))->setValue($header, $name);
        $email->getHeaders()->add($header);

        try {
            $this->transport()->send($email);
            self::fail($name . ' must be refused.');
        } catch (TransportException $transportException) {
            self::assertStringContainsString('header name', $transportException->getMessage());
            self::assertSame([], $this->sent());
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function smuggledHeaderNames(): iterable
    {
        yield 'Bcc:x' => ['Bcc:x', '<eve@evil.test>'];

        yield 'Cc:a@b,x' => ['Cc:eve2@evil.test,x', 'y'];

        yield 'From:x' => ['From:x', '<spoof@evil.test>'];

        yield 'Return-Path:x' => ['Return-Path:x', '<eve@evil.test>'];

        yield 'Resent-To behind a prefix' => ['X:Resent-To', 'eve@evil.test'];

        yield 'Resent-To:x' => ['Resent-To:x', 'eve@evil.test'];

        yield 'To:x' => ['To:x', 'eve@evil.test'];

        yield 'space' => ['X Custom', 'value'];

        yield 'underscore' => ['X_Custom', 'value'];

        yield 'trailing newline' => ["X-Custom\n", 'value'];
    }

    /**
     * Symfony folds a long encoded value over several lines; `wp_mail()` would
     * drop such a line, so it is refused and no line handed to `wp_mail()`
     * holds a CR or LF.
     */
    #[Test]
    public function refusesAHeaderValueThatSpansLines(): void
    {
        $email = $this->email();
        $email->getHeaders()->addTextHeader('X-Note', str_repeat("\u{e7}\u{e3} ", 60));

        try {
            $this->transport()->send($email);
            self::fail('A folded header value must be refused.');
        } catch (TransportException $transportException) {
            self::assertStringContainsString('X-Note', $transportException->getMessage());
            self::assertSame([], $this->sent());
        }
    }

    #[Test]
    public function sendsACustomHeaderOnOneLine(): void
    {
        $email = $this->email();
        $email->getHeaders()->addTextHeader('X-Custom-Header', 'a: b, c@example.com');
        $email->getHeaders()->addTextHeader('X-Short', "\u{e7}\u{e3}");

        $this->transport()->send($email);
        $headers = $this->sent()[0]['headers'];

        self::assertContains('X-Custom-Header: a: b, c@example.com', $headers);
        self::assertContains('X-Short: =?utf-8?Q?=C3=A7=C3=A3?=', $headers);
        foreach ($headers as $line) {
            self::assertMatchesRegularExpression('/^[A-Za-z0-9-]+: [^\r\n\0]*$/D', $line);
        }
    }
}
