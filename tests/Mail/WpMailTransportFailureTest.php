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

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mime\Address;

/**
 * WP-012 rule 10.
 *
 * @internal
 */
final class WpMailTransportFailureTest extends TestCase
{
    use MailStubState;

    #[Test]
    public function throwsWithTheCapturedWpError(): void
    {
        $GLOBALS['__wp_test_mail_result'] = false;
        $GLOBALS['__wp_test_mail_error'] = 'SMTP connect() failed. The following recipients failed: ada@example.com: no such user <cc@example.com>';

        try {
            $this->transport()->send($this->email()->cc('cc@example.com'));
            self::fail('A false return must throw.');
        } catch (TransportException $transportException) {
            self::assertStringNotContainsString('@', $transportException->getMessage(), 'the text of a failure ends in a log');
            self::assertStringContainsString('2 recipient(s)', $transportException->getMessage());
            self::assertStringContainsString('failed: [address]: no such user <[address]>', $transportException->getMessage());
            self::assertStringContainsString('SMTP connect() failed.', $transportException->getMessage());
        }

        self::assertSame(0, $this->hooksLeft('wp_mail_failed'));
        self::assertCount(1, $this->sent(), 'one wp_mail() call carries the whole message');
    }

    #[Test]
    public function noFailureRepeatsAnAddressANameOrTheSubject(): void
    {
        $GLOBALS['__wp_test_mail_result'] = false;
        $GLOBALS['__wp_test_mail_error'] = 'Refused: "Your invoice of March"';

        $messages = [
            $this->email()->subject('Your invoice of March'),
            $this->email()->cc('"x,eve@evil.test,y"@example.com'),
            $this->email()->sender('other@example.com'),
            $this->email()->cc(new Address('cc@example.com', 'Lovelace, Ada')),
            $this->email()->from(new Address('from@example.com', 'Ada <Lovelace>')),
        ];

        foreach ($messages as $message) {
            try {
                $this->transport()->send($message);
                self::fail('Every one of them is refused.');
            } catch (TransportException $transportException) {
                self::assertDoesNotMatchRegularExpression('/@|Lovelace|invoice/', $transportException->getMessage());
            }
        }
    }
}
