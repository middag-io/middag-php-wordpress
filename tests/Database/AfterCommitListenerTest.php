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

use Middag\Framework\Database\AfterCommitQueue;
use Middag\WordPress\Database\AfterCommit;
use Middag\WordPress\Database\AfterCommitListener;
use Middag\WordPress\Database\LateClearings;
use Middag\WordPress\Database\WpdbConnectionAdapter;
use Middag\WordPress\Database\WpTableNames;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;
use Throwable;
use wpdb;

/**
 * What each copy of the library does with the word that another one tells of a
 * boundary, and which word the connection adapter tells for each end.
 *
 * @internal
 */
final class AfterCommitListenerTest extends TestCase
{
    /** @var list<string> */
    private array $ran = [];

    private string $log;

    private false|string $before;

    protected function setUp(): void
    {
        $this->log = (string) tempnam(sys_get_temp_dir(), 'listener');
        $this->before = ini_set('error_log', $this->log);
    }

    protected function tearDown(): void
    {
        ini_set('error_log', (string) $this->before);
        unlink($this->log);
    }

    /**
     * @param list<array{string, int}> $told
     * @param list<string>             $ran
     */
    #[Test]
    #[DataProvider('ends')]
    public function theListFollowsTheDepthAndEndsWithNothingOpen(array $told, array $ran): void
    {
        $queue = new AfterCommitQueue(new NullLogger());
        $listener = new AfterCommitListener($queue, new LateClearings(new wpdb()));

        foreach ($told as [$word, $depth]) {
            $listener->follow($word, $depth);

            self::assertSame($depth > 0, $queue->isOpen(), $word . ' ' . $depth);

            if ($word === 'open') {
                $queue->addFirst(fn (): string => $this->ran[] = 'cache ' . $depth);
                $queue->add(fn (): string => $this->ran[] = 'work ' . $depth);
            }
        }

        self::assertFalse($queue->isOpen(), 'nothing is open after the outermost end');
        self::assertSame($ran, $this->ran);
    }

    /** @return iterable<string, array{list<array{string, int}>, list<string>}> */
    public static function ends(): iterable
    {
        yield 'commit' => [[['open', 1], ['open', 2], ['commit', 1], ['commit', 0]], ['cache 1', 'cache 2', 'work 1', 'work 2']];

        yield 'an inner one undone' => [[['open', 1], ['open', 2], ['rollback', 1], ['commit', 0]], ['cache 1', 'work 1']];

        yield 'the outermost undone' => [[['open', 1], ['open', 2], ['commit', 1], ['rollback', 0]], []];

        yield 'unknown clears the cache and runs no work' => [[['open', 1], ['open', 2], ['unknown', 1], ['unknown', 0]], ['cache 2', 'cache 1']];

        yield 'a word that is not known is as unknown' => [[['open', 1], ['prepared', 0]], ['cache 1']];

        yield 'the end of the inner one was lost' => [[['open', 1], ['open', 2], ['commit', 0]], ['cache 2', 'cache 1', 'work 1']];

        yield 'the end of the outermost was lost' => [[['open', 1], ['open', 1], ['commit', 0]], ['cache 1', 'cache 1', 'work 1']];

        yield 'an open was lost' => [[['open', 2], ['commit', 1], ['commit', 0]], ['cache 2', 'work 2']];
    }

    #[Test]
    public function aWordThatIsNotKnownIsToldInTheLog(): void
    {
        (new AfterCommitListener(new AfterCommitQueue(new NullLogger()), new LateClearings(new wpdb())))->follow('prepared', 0);

        self::assertStringContainsString('"prepared"', (string) file_get_contents($this->log));
    }

    /** A plugin whose container builds the adapter inside the boundary of another one. */
    #[Test]
    public function aCopyThatArrivesLateOpensItsListForWhatIsOpen(): void
    {
        $wpdb = new wpdb();
        $tables = new WpTableNames($wpdb, 'acme_');
        $first = new WpdbConnectionAdapter($wpdb, $tables);
        $first->transaction(static function () use ($wpdb, $first, $tables): void {
            $first->transaction(static function () use ($wpdb, $tables): void {
                // As a copy with other names of the classes: it finds no list of its own.
                $wpdb->middaglib_transaction_state->listeners = [];
                unset($wpdb->middaglib_after_commit_queues);
                new WpdbConnectionAdapter($wpdb, $tables);
                self::assertTrue(AfterCommit::queue($wpdb)->isOpen());
                // The same classes again: the list is not opened twice.
                new WpdbConnectionAdapter($wpdb, $tables);
            });
            self::assertTrue(AfterCommit::queue($wpdb)->isOpen(), 'one of the two is still open');
        });

        self::assertFalse(AfterCommit::queue($wpdb)->isOpen());
    }

    /** It arrives inside a boundary that is in a transaction of other code, and clears again after that one. */
    #[Test]
    public function aCopyThatArrivesLateKnowsThatOtherCodeOpenedTheTransaction(): void
    {
        $wpdb = new wpdb();
        $wpdb->open_elsewhere = true;
        $tables = new WpTableNames($wpdb, 'acme_');
        $first = new WpdbConnectionAdapter($wpdb, $tables);
        $first->transaction(function () use ($wpdb, $tables): void {
            $wpdb->middaglib_transaction_state->listeners = [];
            unset($wpdb->middaglib_after_commit_queues);
            new WpdbConnectionAdapter($wpdb, $tables);
            AfterCommit::queue($wpdb)->addFirst(fn (): string => $this->ran[] = 'cleared', 'prices');
        });
        self::assertSame(['cleared'], $this->ran);

        $first->transaction(static fn (): null => null);
        self::assertSame(['cleared'], $this->ran, 'their transaction is still open');

        $wpdb->open_elsewhere = false;
        $first->transaction(static fn (): null => null);
        $first->transaction(static fn (): null => null);
        self::assertSame(['cleared', 'cleared'], $this->ran);
    }

    /**
     * @param list<array{string, int}> $expected
     */
    #[Test]
    #[DataProvider('works')]
    public function eachEndIsToldWithItsWordAndTheDepthThatResults(callable $work, ?string $refused, array $expected): void
    {
        $wpdb = new class($refused) extends wpdb {
            public function __construct(private readonly ?string $refused) {}

            public function query(string $query): bool|int
            {
                if ($this->answers($query, $answer)) {
                    return $answer;
                }

                $this->sent[] = $query;

                return $query !== $this->refused;
            }
        };
        $adapter = new WpdbConnectionAdapter($wpdb, new WpTableNames($wpdb, 'acme_'));
        $told = [];
        $wpdb->middaglib_transaction_state->listeners = [
            'broken' => static fn (): never => throw new RuntimeException('of another copy'),
            'not a closure' => 'x',
            'another copy' => static function (string $word, int $depth) use (&$told): void {
                $told[] = [$word, $depth];
            },
        ] + $wpdb->middaglib_transaction_state->listeners;

        try {
            $adapter->transaction($work);
        } catch (Throwable) {
            // The end is what is asked for.
        }

        self::assertSame([['over', 0], ...$expected], $told, 'before its START TRANSACTION it knows that no other is open');
        self::assertFalse(AfterCommit::queue($wpdb)->isOpen());
    }

    /** @return iterable<string, array{callable, null|string, list<array{string, int}>}> */
    public static function works(): iterable
    {
        $nothing = static fn (): null => null;
        $fails = static fn (): never => throw new RuntimeException('work');
        $caught = static function (WpdbConnectionAdapter $connection) use ($fails): void {
            try {
                $connection->transaction($fails);
            } catch (RuntimeException) {
                // It goes on.
            }
        };

        yield 'commit' => [$nothing, null, [['open', 1], ['commit', 0]]];

        yield 'an inner one' => [static fn (WpdbConnectionAdapter $connection): mixed => $connection->transaction($nothing), null, [['open', 1], ['open', 2], ['commit', 1], ['commit', 0]]];

        yield 'rollback' => [$fails, null, [['open', 1], ['rollback', 0]]];

        yield 'an inner failure that is caught' => [$caught, null, [['open', 1], ['open', 2], ['rollback', 1], ['rollback', 0]]];

        yield 'an inner rollback that is refused' => [$caught, 'ROLLBACK TO SAVEPOINT wp_adapter_sp_1', [['open', 1], ['open', 2], ['unknown', 1], ['unknown', 0]]];

        yield 'an inner release that is refused' => [static fn (WpdbConnectionAdapter $connection): mixed => $connection->transaction($nothing), 'RELEASE SAVEPOINT wp_adapter_sp_1', [['open', 1], ['open', 2], ['unknown', 1], ['unknown', 0]]];

        yield 'a commit that is refused' => [$nothing, 'COMMIT', [['open', 1], ['unknown', 0]]];

        yield 'the server ended it before the commit' => [$nothing, 'RELEASE SAVEPOINT wp_adapter_sp_0', [['open', 1], ['unknown', 0]]];

        yield 'the server ended it before a failure' => [$fails, 'ROLLBACK TO SAVEPOINT wp_adapter_sp_0', [['open', 1], ['unknown', 0]]];
    }
}
