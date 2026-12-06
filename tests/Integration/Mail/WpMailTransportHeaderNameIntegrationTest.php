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
use Middag\WordPress\Mail\WpMailTransport;
use PHPMailer\PHPMailer\PHPMailer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Header\AbstractHeader;
use Symfony\Component\Mime\Header\UnstructuredHeader;

/**
 * WP-012 rule 6 on the real `wp_mail()`: a header name holding a `:` is
 * refused before `wp_mail()` runs, and a plain custom header reaches
 * PHPMailer as one custom header that adds no recipient.
 *
 * The `phpmailer_init` hook records what `wp_mail()` built and stops the call
 * before PHPMailer sends anything.
 *
 * @internal
 */
#[CoversClass(WpMailTransport::class)]
final class WpMailTransportHeaderNameIntegrationTest extends TestCase
{
    /** @var null|array{from: string, cc: list<string>, bcc: list<string>, custom: list<array{0: string, 1: string}>} */
    private ?array $built = null;

    private ?Closure $recorder = null;

    protected function setUp(): void
    {
        $this->recorder = function (PHPMailer $mailer): never {
            $this->built = [
                'from' => $mailer->From,
                'cc' => array_map(static fn (array $pair): string => (string) $pair[0], $mailer->getCcAddresses()),
                'bcc' => array_map(static fn (array $pair): string => (string) $pair[0], $mailer->getBccAddresses()),
                'custom' => $mailer->getCustomHeaders(),
            ];

            throw new RuntimeException('recorded');
        };
        add_action('phpmailer_init', $this->recorder);
    }

    protected function tearDown(): void
    {
        remove_action('phpmailer_init', $this->recorder);
        $this->recorder = null;
        $this->built = null;
        parent::tearDown();
    }

    #[Test]
    #[DataProvider('smuggledHeaderNames')]
    public function aHeaderNameWithAColonNeverReachesWpMail(string $name, string $value): void
    {
        $email = $this->email();
        $header = new UnstructuredHeader('X-Placeholder', $value);
        (new ReflectionProperty(AbstractHeader::class, 'name'))->setValue($header, $name);
        $email->getHeaders()->add($header);

        try {
            (new WpMailTransport())->send($email);
            self::fail($name . ' must be refused.');
        } catch (TransportException $transportException) {
            self::assertStringContainsString('header name', $transportException->getMessage());
            self::assertNull($this->built, 'wp_mail() must not build a message.');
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

        yield 'To:x' => ['To:x', 'eve@evil.test'];
    }

    #[Test]
    public function aPlainCustomHeaderIsOneCustomHeaderAndAddsNoRecipient(): void
    {
        $email = $this->email();
        $email->getHeaders()->addTextHeader('X-Custom-Header', 'a: b, eve@evil.test');

        try {
            (new WpMailTransport())->send($email);
            self::fail('The recorder stops the send.');
        } catch (RuntimeException $runtimeException) {
            self::assertSame('recorded', $runtimeException->getMessage());
        }

        self::assertNotNull($this->built);
        self::assertSame('shop@example.com', $this->built['from']);
        self::assertSame([], $this->built['cc']);
        self::assertSame([], $this->built['bcc']);
        self::assertContains(['X-Custom-Header', 'a: b, eve@evil.test'], $this->built['custom']);
    }

    private function email(): Email
    {
        return (new Email())->from('Shop <shop@example.com>')->to('ada@example.com')->subject('Hi')->text('Body');
    }
}
