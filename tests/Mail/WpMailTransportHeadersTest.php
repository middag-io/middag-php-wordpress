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

/**
 * WP-012 rule 8.
 *
 * @internal
 */
#[CoversClass(WpMailTransport::class)]
final class WpMailTransportHeadersTest extends TestCase
{
    use MailStubState;

    #[Test]
    public function passesHeadersThroughAndRefusesInjection(): void
    {
        $email = $this->email()->replyTo('help@example.com');
        $email->getHeaders()->addTextHeader('List-Unsubscribe', '<mailto:unsub@example.com>');
        $email->getHeaders()->addTextHeader('X-Campaign', 'spring');

        $this->transport()->send($email);
        $headers = $this->sent()[0]['headers'];

        self::assertContains('From: ' . (new Address('shop@example.com', 'Shop'))->toString(), $headers);
        self::assertContains('Reply-To: help@example.com', $headers);
        self::assertContains('List-Unsubscribe: <mailto:unsub@example.com>', $headers);
        self::assertContains('X-Campaign: spring', $headers);
        foreach ($headers as $line) {
            self::assertDoesNotMatchRegularExpression('/^(To|Subject|Date|Message-ID|MIME-Version):/i', $line);
        }

        try {
            $this->transport()->send($this->email()->subject("Hi\r\nBcc: eve@example.com"));
            self::fail('A CR or LF in a header must be refused.');
        } catch (TransportException) {
            self::assertCount(1, $this->sent());
        }
    }

    #[Test]
    #[DataProvider('splitHeaders')]
    public function aCommaInADisplayNameAddsNoRecipient(string $method): void
    {
        $email = $this->email()->{$method}(new Address('visitor@example.com', 'Ann,attacker@evil.test,x'));

        try {
            $this->transport()->send($email);
            self::fail('A comma in a display name must be refused.');
        } catch (TransportException $transportException) {
            self::assertStringContainsString('comma', $transportException->getMessage());
            self::assertCount(0, $this->sent());
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function splitHeaders(): iterable
    {
        yield 'Reply-To' => ['replyTo'];

        yield 'Cc' => ['cc'];

        yield 'Bcc' => ['bcc'];
    }

    /**
     * `wp_mail()` splits on the comma inside a quoted local part or a domain
     * literal, so the address is refused in every header before `wp_mail()`.
     */
    #[Test]
    #[DataProvider('smuggledAddresses')]
    public function anAddressThatWpMailWouldSplitIsRefused(string $method, string $address): void
    {
        $email = $method === 'from'
            ? (new Email())->from(new Address($address))->to('buyer@example.com')->subject('Hi')->text('Body')
            : $this->email()->{$method}(new Address($address));
        // A set Message-ID keeps Symfony from deriving one from the From address,
        // so the transport's own check is what refuses it.
        $email->getHeaders()->addIdHeader('Message-ID', 'fixed@example.com');

        try {
            $this->transport()->send($email);
            self::fail('An address that wp_mail() would split must be refused.');
        } catch (TransportException $transportException) {
            self::assertStringContainsString('address', $transportException->getMessage());
            self::assertCount(0, $this->sent());
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function smuggledAddresses(): iterable
    {
        $methods = ['From' => 'from', 'To' => 'to', 'Cc' => 'cc', 'Bcc' => 'bcc', 'Reply-To' => 'replyTo'];

        foreach ($methods as $header => $method) {
            yield $header . ' quoted local part' => [$method, '"x,attacker@evil.test,y"@example.com'];

            yield $header . ' domain literal' => [$method, 'a@[x,attacker@evil.test,y]'];
        }

        yield 'To quoted space' => ['to', '"a b"@example.com'];

        yield 'Cc quoted semicolon' => ['cc', '"a;b"@example.com'];

        yield 'Bcc quoted angle bracket' => ['bcc', '"a<b"@example.com'];
    }

    #[Test]
    public function aPlainAddressInEveryHeaderIsSent(): void
    {
        $email = $this->email()->cc('cc@example.com')->bcc('bcc@example.com')->replyTo('help@example.com');

        $this->transport()->send($email);

        self::assertCount(1, $this->sent());
    }

    #[Test]
    public function aCommaInTheFromNameIsQuotedAndSent(): void
    {
        $email = $this->email()->from(new Address('shop@example.com', 'Shop, Inc'));

        $this->transport()->send($email);

        self::assertContains('From: "Shop, Inc" <shop@example.com>', $this->sent()[0]['headers']);
    }

    #[Test]
    public function aQuoteOrBackslashInADisplayNameIsEscaped(): void
    {
        $email = $this->email()->cc(new Address('ann@example.com', 'Ann "the \ boss" Lee'));

        $this->transport()->send($email);

        self::assertContains('Cc: "Ann \"the \\\ boss\" Lee" <ann@example.com>', $this->sent()[0]['headers']);
    }

    #[Test]
    public function anAddressWithoutADisplayNameIsBare(): void
    {
        $this->transport()->send($this->email()->bcc('audit@example.com'));

        self::assertContains('Bcc: audit@example.com', $this->sent()[0]['headers']);
    }

    /**
     * Symfony strips CR and LF from a name it is given; the transport still
     * refuses one that reaches it, so the guard does not rest on that.
     */
    #[Test]
    #[DataProvider('lineBreaks')]
    public function aLineBreakInADisplayNameIsRefused(string $method, string $break): void
    {
        $address = new Address('eve@example.com', 'Eve');
        (new ReflectionProperty(Address::class, 'name'))->setValue($address, 'Eve' . $break . 'Bcc: x@evil.test');

        $email = $this->email();
        if ($method === 'from') {
            $email = (new Email())->from($address)->to('buyer@example.com')->subject('Hi')->text('Body');
        } else {
            $email->{$method}($address);
        }

        try {
            $this->transport()->send($email);
            self::fail('A line break in a display name must be refused.');
        } catch (TransportException) {
            self::assertCount(0, $this->sent());
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function lineBreaks(): iterable
    {
        foreach (['CR' => "\r", 'LF' => "\n", 'CRLF' => "\r\n"] as $label => $break) {
            yield 'From ' . $label => ['from', $break];

            yield 'Reply-To ' . $label => ['replyTo', $break];

            yield 'Cc ' . $label => ['cc', $break];

            yield 'Bcc ' . $label => ['bcc', $break];
        }
    }
}
