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
 * WP-012, item 9.
 *
 * @internal
 */
#[CoversClass(WpMailTransport::class)]
final class WpMailTransportAttachmentsTest extends TestCase
{
    use MailStubState;

    #[Test]
    public function usesPathsAndCleansTemporaryFiles(): void
    {
        $file = (string) realpath(__DIR__ . '/Fixture/templates/emails/welcome.php');

        $this->transport()->send($this->email()->attachFromPath($file, 'welcome.txt')->attach('in memory', 'note.txt'));
        $sent = $this->sent()[0];

        self::assertSame($file, $sent['attachments']['welcome.txt']);
        $temporary = $sent['attachments']['note.txt'];
        self::assertNotSame($file, $temporary);
        self::assertTrue($sent['attachments_existed']['note.txt'], 'the temporary file exists during the call');
        self::assertFileDoesNotExist($temporary, 'and is deleted after it');

        $GLOBALS['__wp_test_mail_result'] = false;

        try {
            $this->transport()->send($this->email()->attach('again', 'again.txt'));
            self::fail('A failed send must throw.');
        } catch (TransportException) {
            self::assertFileDoesNotExist($this->sent()[1]['attachments']['again.txt'], 'deleted on failure too');
        }
    }
}
