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
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\RawMessage;

/**
 * WP-012, items 4 and 5.
 *
 * @internal
 */
#[CoversClass(WpMailTransport::class)]
final class WpMailTransportRecipientsTest extends TestCase
{
    use MailStubState;

    #[Test]
    public function refusesRawMessageAndEnvelopeOnlyRecipientAndSendsNothing(): void
    {
        try {
            $this->transport()->send(new RawMessage('x'), new Envelope(new Address('shop@example.com'), [new Address('ada@example.com')]));
            self::fail('A RawMessage must be refused.');
        } catch (TransportException) {
            self::assertSame([], $this->sent());
        }

        try {
            $this->transport()->send($this->email(), new Envelope(new Address('shop@example.com'), [new Address('ada@example.com'), new Address('eve@example.com')]));
            self::fail('An envelope-only recipient must be refused.');
        } catch (TransportException $transportException) {
            self::assertStringContainsString('eve@example.com', $transportException->getMessage());
            self::assertSame([], $this->sent());
        }

        $this->transport()->send($this->email()->cc('cc@example.com')->bcc('bcc@example.com'));
        $sent = $this->sent();
        self::assertCount(1, $sent);
        self::assertSame(['ada@example.com'], $sent[0]['to']);
        self::assertContains('Cc: cc@example.com', $sent[0]['headers']);
        self::assertContains('Bcc: bcc@example.com', $sent[0]['headers']);
    }
}
