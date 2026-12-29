<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Mail;

use Closure;
use Middag\Framework\Mail\RefusedRecipientsException;
use Middag\WordPress\Mail\WpMailTransport;
use PHPMailer\PHPMailer\PHPMailer;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mime\Email;

/**
 * WordPress keeps one PHPMailer for the process, and so one connection. After a
 * server that did not answer, the next message goes by a new one.
 *
 * @internal
 */
final class WpMailTransportConnectionIntegrationTest extends TestCase
{
    /** @var resource */
    private $server;

    /** @var array<int, resource> */
    private array $pipes = [];

    private Closure $bySmtp;

    protected function setUp(): void
    {
        $server = proc_open([PHP_BINARY, __DIR__ . '/smtp-server.php'], [1 => ['pipe', 'w']], $this->pipes);
        self::assertIsResource($server);
        $this->server = $server;
        $port = (int) fgets($this->pipes[1]);
        unset($GLOBALS['phpmailer']);
        $this->bySmtp = static function (PHPMailer $mailer) use ($port): void {
            $mailer->isSMTP();
            $mailer->Host = '127.0.0.1';
            $mailer->Port = $port;
            $mailer->SMTPAutoTLS = false;
            $mailer->SMTPKeepAlive = true;
            $mailer->getSMTPInstance()->Timelimit = 2;
        };
        add_action('phpmailer_init', $this->bySmtp);
    }

    protected function tearDown(): void
    {
        remove_action('phpmailer_init', $this->bySmtp);
        unset($GLOBALS['phpmailer']);
        proc_terminate($this->server, 9);
        proc_close($this->server);
    }

    #[Test]
    public function theMessageAfterAServerThatDidNotAnswerIsSent(): void
    {
        $transport = new WpMailTransport();
        $email = (new Email())->from('shop@example.com')->to('ada@example.com')->text('Hi');

        try {
            $transport->send((clone $email)->subject('silence'));
            self::fail('The server answered nothing.');
        } catch (RefusedRecipientsException $exception) {
            self::assertStringContainsString('ata not accepted', $exception->getMessage());
        }

        $mailer = $GLOBALS['phpmailer'];
        self::assertInstanceOf(PHPMailer::class, $mailer);
        self::assertFalse($mailer->getSMTPInstance()->connected());

        self::assertNotNull($transport->send((clone $email)->subject('second')));
        self::assertSame($mailer, $GLOBALS['phpmailer']);
        self::assertTrue($mailer->SMTPKeepAlive);
        self::assertTrue($mailer->getSMTPInstance()->connected(), 'after a message that was sent, the connection is the one that the host wants');
    }
}
