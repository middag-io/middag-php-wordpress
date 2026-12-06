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
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mime\Address;

/**
 * WP-012, item 8.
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
}
