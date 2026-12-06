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
}
