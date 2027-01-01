<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Database;

use Middag\Framework\Database\Contract\TransactionManagerInterface;
use Middag\Framework\Database\OutsideInTransactionException;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Tests\Integration\Database\Fixture\AcmeTransactionKernel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Email;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * An e-mail and a call to another system do not leave in a transaction that may
 * still be undone, also when WordPress had one open before.
 *
 * @internal
 */
final class NothingLeavesInsideATransactionTest extends TestCase
{
    /** @var list<array<string, mixed>> */
    private array $mails = [];

    protected function setUp(): void
    {
        WpKernel::resetAll();
        AcmeTransactionKernel::init();
        add_filter('pre_wp_mail', $this->keep(...), 10, 2);
    }

    protected function tearDown(): void
    {
        $GLOBALS['wpdb']->query('ROLLBACK');
        remove_all_filters('pre_wp_mail');
        WpKernel::resetAll();
    }

    #[Test]
    #[DataProvider('hosts')]
    public function anEmailAndACallAreRefused(bool $hostHasOneOpen): void
    {
        $manager = AcmeTransactionKernel::get(TransactionManagerInterface::class);
        $transport = AcmeTransactionKernel::get(TransportInterface::class);
        $client = AcmeTransactionKernel::get(HttpClientInterface::class);
        self::assertInstanceOf(TransactionManagerInterface::class, $manager);
        self::assertInstanceOf(TransportInterface::class, $transport);
        self::assertInstanceOf(HttpClientInterface::class, $client);
        $email = (new Email())->from('from@example.org')->to('customer@example.org')->subject('Hello')->text('Text');
        $works = [static fn (): mixed => $transport->send($email), static fn (): mixed => $client->request('GET', 'https://example.org/')];

        foreach ($works as $work) {
            if ($hostHasOneOpen) {
                $GLOBALS['wpdb']->query('START TRANSACTION');
            }

            try {
                $manager->executeAtomic($work);
                self::fail('It left inside the transaction.');
            } catch (OutsideInTransactionException $refused) {
                self::assertSame([], $this->mails);
            }
        }

        $transport->send($email);
        self::assertCount(1, $this->mails, 'outside, it leaves');
    }

    /** @return iterable<string, array{bool}> */
    public static function hosts(): iterable
    {
        yield 'a transaction of the plugin' => [false];

        yield 'after one that the host opened' => [true];
    }

    /** @param array<string, mixed> $mail */
    private function keep(mixed $answer, array $mail): bool
    {
        $this->mails[] = $mail;

        return true;
    }
}
