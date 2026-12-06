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
use stdClass;

/**
 * WP-012, item 7.
 *
 * @internal
 */
#[CoversClass(WpMailTransport::class)]
final class WpMailTransportBodyTest extends TestCase
{
    use MailStubState;

    #[Test]
    public function carriesTheTextAlternativeAndLeavesNoHook(): void
    {
        // Another plugin's mail inside the call: its PHPMailer body differs, so it keeps its own AltBody.
        $nested = new stdClass();
        $nested->Body = 'other plugin';
        $nested->AltBody = 'untouched';

        $this->transport()->send($this->email()->html('<p>Rich</p>'));
        $sent = $this->sent()[0];
        self::assertSame('<p>Rich</p>', $sent['message']);
        self::assertSame('Plain body', $sent['alt_body']);
        self::assertContains('Content-Type: text/html; charset=UTF-8', $sent['headers']);
        self::assertSame(0, $this->hooksLeft('phpmailer_init'));
        self::assertSame(0, $this->hooksLeft('wp_mail_failed'));

        // The one-shot action acts only on the PHPMailer whose Body is its HTML.
        $GLOBALS['__wp_test_mail_during'] = static function () use ($nested): void {
            do_action('phpmailer_init', $nested);
        };
        $this->transport()->send($this->email()->html('<p>Again</p>'));
        self::assertSame('untouched', $nested->AltBody);

        $this->transport()->send($this->email());
        $plain = $this->sent()[2];
        self::assertSame('Plain body', $plain['message']);
        self::assertSame('', $plain['alt_body']);
        self::assertContains('Content-Type: text/plain; charset=UTF-8', $plain['headers']);
    }
}
