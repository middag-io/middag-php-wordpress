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

use Closure;
use Middag\Framework\Cache\Internal\GuardedPool;
use Middag\Framework\Cache\Internal\OpenTransaction;
use Middag\Framework\Database\AfterCommitQueue;
use Middag\WordPress\Database\AfterCommit;
use Middag\WordPress\Database\ServerTransaction;
use Middag\WordPress\Database\WpdbConnectionAdapter;
use Middag\WordPress\Database\WpTableNames;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use wpdb;

/**
 * "No transaction is open" is an error for the server, and for `$wpdb`. It is the
 * common answer, in every page: no list of errors, no log and no other code sees it.
 *
 * @internal
 */
final class QuestionThatLeavesNothingTest extends TestCase
{
    private string $log;

    private false|string $before;

    private mixed $errors;

    protected function setUp(): void
    {
        global $wpdb, $EZSQL_ERROR;

        $this->errors = $EZSQL_ERROR;
        $this->log = (string) tempnam(sys_get_temp_dir(), 'question');
        $this->before = ini_set('error_log', $this->log);
        // Each error goes to the log of PHP, as with WP_DEBUG.
        $wpdb->show_errors();
        $wpdb->suppress_errors(false);
    }

    protected function tearDown(): void
    {
        global $wpdb, $EZSQL_ERROR;

        $wpdb->query('ROLLBACK');
        $wpdb->hide_errors();
        $EZSQL_ERROR = $this->errors;
        ini_set('error_log', (string) $this->before);
        unlink($this->log);
    }

    /**
     * @param Closure(wpdb): mixed $work
     */
    #[Test]
    #[DataProvider('works')]
    public function noErrorIsKeptShownOrLogged(string $open, Closure $work): void
    {
        global $wpdb, $EZSQL_ERROR;

        $wpdb->query($open);
        $EZSQL_ERROR = [['query' => 'of other code', 'error_str' => 'its error']];
        $this->expectOutputString('');
        $work($wpdb);

        self::assertSame([['query' => 'of other code', 'error_str' => 'its error']], $EZSQL_ERROR);
        self::assertSame('', $wpdb->last_error);
        self::assertSame('', file_get_contents($this->log));
    }

    /** @return iterable<string, array{string, Closure(wpdb): mixed}> */
    public static function works(): iterable
    {
        $works = [
            'the question' => static fn (wpdb $wpdb): bool => ServerTransaction::isOpen($wpdb),
            'a clearing of the cache' => static fn (wpdb $wpdb): bool => self::cache($wpdb)->deleteItem('k'),
            'transaction()' => static fn (wpdb $wpdb): mixed => self::connection($wpdb)->transaction(static fn (): null => null),
        ];

        foreach (['DO 1' => 'none is open', 'START TRANSACTION' => 'one is open'] as $open => $state) {
            foreach ($works as $name => $work) {
                yield $name . ', ' . $state => [$open, $work];
            }
        }
    }

    /** A plugin sends a statement, clears its cache and then looks at how the statement went. */
    #[Test]
    #[DataProvider('states')]
    public function theCodeAroundAClearingStillReadsItsOwnStatement(string $open): void
    {
        global $wpdb, $EZSQL_ERROR;

        $cache = self::cache($wpdb);
        $public = static fn (): array => array_diff_key(get_object_vars($wpdb), ['num_queries' => 0, 'queries' => 0, 'middaglib_transaction_state' => 0]);
        $wpdb->query($open);
        $wpdb->query("UPDATE {$wpdb->options} SET autoload = 'x' WHERE option_name = 'siteurl'");
        self::assertSame(1, $wpdb->rows_affected);
        $of = $public();
        $cache->deleteItem('k');
        self::assertEquals($of, $public());
        $wpdb->query("UPDATE {$wpdb->options} SET autoload = 'on' WHERE option_name = 'siteurl'");

        $wpdb->get_results("SELECT option_name FROM {$wpdb->options} LIMIT 2");
        $of = $public();
        $cache->deleteItem('k');
        self::assertEquals($of, $public());
        self::assertCount(2, $wpdb->last_result);

        $wpdb->hide_errors();
        $wpdb->suppress_errors(true);
        $wpdb->query('SELECT nothing FROM nowhere');
        $of = $public();
        $listed = $EZSQL_ERROR;
        self::assertNotSame('', $wpdb->last_error);
        $cache->deleteItem('k');
        self::assertEquals($of, $public());
        self::assertSame($listed, $EZSQL_ERROR);
    }

    /** @return iterable<string, array{string}> */
    public static function states(): iterable
    {
        yield 'none is open' => ['DO 1'];

        yield 'one is open' => ['START TRANSACTION'];
    }

    private static function cache(wpdb $wpdb): GuardedPool
    {
        self::connection($wpdb);

        return GuardedPool::over(new ArrayAdapter(), transaction: new OpenTransaction(static fn (): AfterCommitQueue => AfterCommit::queue($wpdb)));
    }

    private static function connection(wpdb $wpdb): WpdbConnectionAdapter
    {
        return new WpdbConnectionAdapter($wpdb, new WpTableNames($wpdb, 'question_'));
    }
}
