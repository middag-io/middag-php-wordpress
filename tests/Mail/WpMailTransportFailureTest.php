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

use Error;
use Middag\Framework\Mail\RefusedRecipientsException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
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
        } catch (RefusedRecipientsException $transportException) {
            self::assertEquals([new Address('ada@example.com'), new Address('cc@example.com')], $transportException->refused);
            self::assertSame([[], []], [$transportException->delivered, $transportException->unknown]);
            self::assertStringNotContainsString('@', $transportException->getMessage(), 'the text of a failure ends in a log');
            self::assertStringContainsString('2 refused, 0 delivered, 0 unknown', $transportException->getMessage());
            self::assertStringContainsString('failed: [address]: no such user <[address]>', $transportException->getMessage());
            self::assertStringContainsString('SMTP connect() failed.', $transportException->getMessage());
        }

        self::assertSame(0, $this->hooksLeft('wp_mail_failed'));
        self::assertCount(1, $this->sent(), 'one wp_mail() call carries the whole message');
    }

    #[Test]
    #[DataProvider('mailers')]
    public function theConnectionIsClosedOnlyAfterAFailureOfPhpMailerBySmtp(bool $sent, string $way, bool $isUsed, int $closed): void
    {
        $connection = new class {
            public int $closed = 0;

            public function close(): void
            {
                ++$this->closed;
            }
        };
        $mailer = new class($way, $connection) {
            public function __construct(public string $Mailer, private readonly object $connection) {}

            public function getSMTPInstance(): object
            {
                return $this->connection;
            }
        };
        $GLOBALS['phpmailer'] = $mailer;
        $GLOBALS['__wp_test_mail_result'] = $sent;
        $GLOBALS['__wp_test_mail_uses_mailer'] = $isUsed;

        try {
            $this->transport()->send($this->email());
        } catch (RefusedRecipientsException) {
            self::assertFalse($sent);
        } finally {
            unset($GLOBALS['phpmailer'], $GLOBALS['__wp_test_mail_uses_mailer']);
        }

        self::assertSame($closed, $connection->closed);
        self::assertSame(0, $this->hooksLeft('phpmailer_init'));
    }

    /** @return iterable<string, array{bool, string, bool, int}> */
    public static function mailers(): iterable
    {
        yield 'it failed' => [false, 'smtp', true, 1];

        yield 'it was sent' => [true, 'smtp', true, 0];

        yield 'it goes by the program of the server' => [false, 'mail', true, 0];

        yield 'another plugin refused it before PHPMailer' => [false, 'smtp', false, 0];
    }

    #[Test]
    #[DataProvider('mailersThatThrow')]
    public function whoSentHearsWhyTheMessageFailedWhenTheConnectionCannotBeClosed(object $mailer): void
    {
        $GLOBALS['phpmailer'] = $mailer;
        $GLOBALS['__wp_test_mail_result'] = false;
        $GLOBALS['__wp_test_mail_error'] = 'SMTP Error: data not accepted.';

        try {
            $this->transport()->send($this->email());
            self::fail('A false return must throw.');
        } catch (RefusedRecipientsException $refusedRecipientsException) {
            self::assertStringContainsString('data not accepted', $refusedRecipientsException->getMessage());
        } finally {
            unset($GLOBALS['phpmailer']);
        }

        self::assertSame([0, 0], [$this->hooksLeft('phpmailer_init'), $this->hooksLeft('wp_mail_failed')]);
    }

    /** @return iterable<string, array{object}> */
    public static function mailersThatThrow(): iterable
    {
        yield 'it gives no connection' => [new class {
            public string $Mailer = 'smtp';

            public function getSMTPInstance(): never
            {
                throw new RuntimeException('no connection');
            }
        }];

        yield 'the connection does not close' => [new class {
            public string $Mailer = 'smtp';

            public function getSMTPInstance(): object
            {
                return new class {
                    public function close(): never
                    {
                        throw new Error('not closed');
                    }
                };
            }
        }];
    }

    #[Test]
    public function aMailerThatIsNoPhpMailerIsLeftAlone(): void
    {
        $GLOBALS['phpmailer'] = (object) ['Mailer' => 'smtp'];
        $GLOBALS['__wp_test_mail_result'] = false;

        $this->expectException(RefusedRecipientsException::class);

        try {
            $this->transport()->send($this->email());
        } finally {
            unset($GLOBALS['phpmailer']);
        }
    }

    #[Test]
    #[DataProvider('failures')]
    public function whoWasRefusedIsOnlyWhoWordPressNames(string $failure, array $refused, array $unknown): void
    {
        $GLOBALS['__wp_test_mail_result'] = false;
        $GLOBALS['__wp_test_mail_error'] = $failure;

        try {
            $this->transport()->send($this->email()->cc('cc@example.com', 'shop@example.com', "o'brien@example.com", 'brien@example.com'));
            self::fail('A false return must throw.');
        } catch (RefusedRecipientsException $refusedRecipientsException) {
            $addresses = static fn (array $list): array => array_map(static fn (Address $address): string => $address->getAddress(), $list);
            self::assertSame([$refused, [], $unknown], [$addresses($refusedRecipientsException->refused), $addresses($refusedRecipientsException->delivered), $addresses($refusedRecipientsException->unknown)]);
        }
    }

    /**
     * @return iterable<string, array{string, list<string>, list<string>}>
     */
    public static function failures(): iterable
    {
        $all = ['ada@example.com', 'cc@example.com', 'shop@example.com', "o'brien@example.com", 'brien@example.com'];

        yield 'one of them' => ['SMTP Error: The following recipients failed: CC@example.com: no such user', ['cc@example.com'], array_values(array_diff($all, ['cc@example.com']))];

        yield 'an address with an apostrophe' => ["Refused: o'brien@example.com.", ["o'brien@example.com"], array_values(array_diff($all, ["o'brien@example.com"]))];

        yield 'an address between quotes' => ["Refused: 'brien@example.com'", ['brien@example.com'], array_values(array_diff($all, ['brien@example.com']))];

        yield 'nobody' => ['Could not instantiate mail function.', [], $all];

        yield 'an address that has the one of a recipient inside' => ['Refused: ada@example.com.test, xada@example.com', [], $all];

        yield 'the sender, who receives it too' => ['The following From address failed: shop@example.com', [], $all];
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
            } catch (TransportExceptionInterface $transportException) {
                self::assertDoesNotMatchRegularExpression('/@|Lovelace|invoice/', $transportException->getMessage());
            }
        }
    }

    #[Test]
    public function aSubjectOrANameThatIsANumberIsHiddenToo(): void
    {
        $GLOBALS['__wp_test_mail_result'] = false;
        $GLOBALS['__wp_test_mail_error'] = 'Message 123456 to 42 was refused.';

        try {
            $this->transport()->send($this->email()->subject('123456')->cc(new Address('cc@example.com', '42')));
            self::fail('A false return must throw.');
        } catch (RefusedRecipientsException $refusedRecipientsException) {
            self::assertStringContainsString('Message [subject] to [name] was refused.', $refusedRecipientsException->getMessage());
        }
    }

    #[Test]
    public function aNameThatTheErrorRepeatsIsHidden(): void
    {
        $GLOBALS['__wp_test_mail_result'] = false;
        $GLOBALS['__wp_test_mail_error'] = "Could not deliver \"cc\" to \"João Souza\" <joao@example.com>, o'brien@example.com and João. The account cc@example.com is full.";

        try {
            $this->transport()->send($this->email()->subject('cc')->cc(new Address('joao@example.com', 'João Souza'), new Address('cc@example.com', 'João'), "o'brien@example.com"));
            self::fail('A false return must throw.');
        } catch (RefusedRecipientsException $refusedRecipientsException) {
            self::assertStringContainsString('Could not deliver "[subject]" to "[name]" <[address]>, [address] and [name]. The account [address] is full.', $refusedRecipientsException->getMessage());
        }
    }
}
