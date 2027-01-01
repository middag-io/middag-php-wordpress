<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Database;

use Middag\WordPress\Database\ServerTransaction;
use Middag\WordPress\Database\WpdbConnectionAdapter;
use Middag\WordPress\Database\WpTableNames;
use Middag\WordPress\Exception\WordPressDatabaseException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use wpdb;

/**
 * The question to the server, on a `$wpdb` with no mysqli. The real answers are
 * in `tests/Integration/Database/TransactionOfOtherCodeTest`.
 *
 * @internal
 */
final class ServerTransactionTest extends TestCase
{
    #[Test]
    public function theTwoAnswersAreReadAndNoErrorStays(): void
    {
        $wpdb = new wpdb();
        self::assertFalse(ServerTransaction::isOpen($wpdb));
        self::assertSame('', $wpdb->last_error);

        $wpdb->open_elsewhere = true;
        self::assertTrue(ServerTransaction::isOpen($wpdb));
    }

    /** Nobody knows whether one is open, so nothing that could save it is sent. */
    #[Test]
    #[DataProvider('otherAnswers')]
    public function anyOtherAnswerStopsTheWork(string $failing, string $error): void
    {
        $wpdb = new class($failing, $error) extends wpdb {
            /** @var list<string> */
            public array $seen = [];

            /** @var list<bool> */
            public array $suppressed = [];

            public function __construct(private readonly string $failing, private readonly string $error) {}

            public function query(string $query): bool|int
            {
                $this->seen[] = $query;

                if (str_starts_with($query, $this->failing)) {
                    $this->last_error = $this->error;

                    return false;
                }

                return 1;
            }

            public function suppress_errors(bool $suppress = true): bool
            {
                $this->suppressed[] = $suppress;

                return false;
            }
        };
        $ran = false;

        try {
            (new WpdbConnectionAdapter($wpdb, new WpTableNames($wpdb, 'acme_')))->transaction(static function () use (&$ran): void {
                $ran = true;
            });
            self::fail('The transaction opened with no answer.');
        } catch (WordPressDatabaseException $wordPressDatabaseException) {
            self::assertStringContainsString('did not say whether a transaction is open', $wordPressDatabaseException->getMessage());
        }

        self::assertFalse($ran);
        self::assertFalse((new WpdbConnectionAdapter($wpdb, new WpTableNames($wpdb, 'acme_')))->afterCommit(static function () use (&$ran): void {
            $ran = true;
        }));
        self::assertFalse($ran, 'a work of after the commit does not run either');
        self::assertSame([], preg_grep('/SAVEPOINT middaglib_ask_/', $wpdb->seen, PREG_GREP_INVERT));
        self::assertSame([true, false, true, false], $wpdb->suppressed);
    }

    /** @return iterable<string, array{string, string}> */
    public static function otherAnswers(): iterable
    {
        yield 'the first statement fails' => ['SAVEPOINT', 'MySQL server has gone away'];

        yield 'the second one fails for another reason' => ['RELEASE', 'MySQL server has gone away'];

        yield 'a drop-in says nothing' => ['RELEASE', ''];
    }
}
