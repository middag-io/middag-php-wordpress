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

/**
 * WP-012, item 10.
 *
 * @internal
 */
#[CoversClass(WpMailTransport::class)]
final class WpMailTransportFailureTest extends TestCase
{
    use MailStubState;

    #[Test]
    public function throwsWithTheCapturedWpError(): void
    {
        $GLOBALS['__wp_test_mail_result'] = false;
        $GLOBALS['__wp_test_mail_error'] = 'SMTP connect() failed.';

        try {
            $this->transport()->send($this->email()->cc('cc@example.com'));
            self::fail('A false return must throw.');
        } catch (TransportException $transportException) {
            self::assertStringContainsString('ada@example.com', $transportException->getMessage());
            self::assertStringContainsString('cc@example.com', $transportException->getMessage());
            self::assertStringContainsString('SMTP connect() failed.', $transportException->getMessage());
        }

        self::assertSame(0, $this->hooksLeft('wp_mail_failed'));
        self::assertCount(1, $this->sent(), 'one wp_mail() call carries the whole message');
    }
}
