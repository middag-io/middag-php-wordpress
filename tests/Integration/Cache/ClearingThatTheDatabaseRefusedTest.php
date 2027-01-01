<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Cache;

use Closure;
use Middag\Framework\Cache\CacheBindings;
use Middag\Framework\Cache\Internal\FailurePause;
use Middag\Framework\Cache\Internal\GuardedPool;
use Middag\Framework\Exception\MiddagInfrastructureException;
use Middag\Framework\Logging\DebugSwitch;
use Middag\WordPress\Cache\WpObjectCacheAdapter;
use Middag\WordPress\Database\WpDatabaseError;
use Middag\WordPress\Exception\WordPressDatabaseException;
use Middag\WordPress\Tests\Bus\Fixture\RecordingLogger;
use mysqli;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Clock\MockClock;
use wpdb;

/**
 * The database keeps a transient that it was asked to delete, because another
 * connection holds the row. The pool says so, and does not wait twice.
 *
 * @internal
 */
#[CoversClass(WpObjectCacheAdapter::class)]
final class ClearingThatTheDatabaseRefusedTest extends TestCase
{
    use HoldsTheRowsOfAGroup;

    use LosesTheDatabase;

    private const string GROUP = 'acme_refused_wp';

    private ?bool $external = null;

    protected function setUp(): void
    {
        $this->external = wp_using_ext_object_cache(false);
        $pool = $this->pool();
        self::assertTrue($pool->clear());
        self::assertTrue($pool->save($pool->getItem('k')->set('old')));
        self::assertTrue($pool->save($pool->getItem('j')->set('old')));
    }

    protected function tearDown(): void
    {
        $this->letTheRowsGo();
        $this->bringTheDatabaseBack();
        $this->pool()->clear();
        wp_using_ext_object_cache($this->external);
    }

    /**
     * @param Closure(CacheItemPoolInterface): bool $clear
     * @param int                                   $deletes how many statements delete a row: two for each value that leaves
     */
    #[Test]
    #[DataProvider('clearings')]
    public function theAnswerIsFalseAndTheLogHasTheCause(string $held, Closure $clear, int $deletes): void
    {
        $logger = new RecordingLogger();
        $pool = $this->pool();
        $pool->setLogger($logger);
        $sent = [];
        $listen = static function (string $query) use (&$sent): string {
            $sent[] = $query;

            return $query;
        };
        $this->holdTheRowsOf(self::GROUP, $held);
        add_filter('query', $listen);

        try {
            self::assertFalse($clear($pool));
        } finally {
            remove_filter('query', $listen);
        }

        $causes = array_values(array_filter(array_map(static fn (array $record): mixed => $record['context']['cause'] ?? null, $logger->records)));
        self::assertCount(1, $causes);
        self::assertInstanceOf(WordPressDatabaseException::class, $causes[0]);
        self::assertStringContainsString('Lock wait timeout exceeded', $causes[0]->getMessage());
        self::assertCount($deletes, array_filter($sent, static fn (string $query): bool => str_starts_with($query, 'DELETE')), 'The same row was asked for twice.');
        self::assertSame('old', $this->inAnotherProcess('k'));

        $this->letTheRowsGo();
        self::assertTrue($clear($pool));
        self::assertNull($this->inAnotherProcess('k'));
    }

    /**
     * A process that goes on, such as a worker, clears again after the pause.
     *
     * @param Closure(CacheItemPoolInterface): bool $clear
     */
    #[Test]
    #[DataProvider('clearings')]
    public function theGuardOfTheFrameworkClearsAgain(string $held, Closure $clear): void
    {
        $clock = new MockClock();
        $pool = GuardedPool::over($this->pool(), new FailurePause(clock: $clock));
        $this->holdTheRowsOf(self::GROUP, $held);
        self::assertFalse($clear($pool));
        $this->letTheRowsGo();
        self::assertSame('old', $this->inAnotherProcess('k'));

        $clock->sleep(CacheBindings::DEFAULT_FAILURE_PAUSE + 1);
        $pool->deleteItem('another');
        self::assertNull($this->inAnotherProcess('k'));
    }

    /**
     * @return iterable<string, array{string, Closure(CacheItemPoolInterface): bool, int}>
     */
    public static function clearings(): iterable
    {
        yield 'one key' => [':k', static fn (CacheItemPoolInterface $pool): bool => $pool->deleteItem('k'), 1];

        yield 'two keys, one of them held' => [':k', static fn (CacheItemPoolInterface $pool): bool => $pool->deleteItems(['k', 'j']), 3];

        yield 'everything, by the version' => [':', static fn (CacheItemPoolInterface $pool): bool => $pool->clear(), 0];
    }

    /**
     * @param list<string> $order
     */
    #[Test]
    #[TestWith([['k', 'j']])]
    #[TestWith([['j', 'k']])]
    public function aRowThatIsHeldStopsNoOtherAndMakesNoReadingWait(array $order): void
    {
        $clock = new MockClock();
        $pool = GuardedPool::over($this->pool(), new FailurePause(clock: $clock));
        $this->holdTheRowsOf(self::GROUP, ':k');

        foreach ($order as $key) {
            self::assertSame($key === 'j', $pool->deleteItem($key));
        }

        self::assertNull($this->inAnotherProcess('j'));
        self::assertSame('old', $this->inAnotherProcess('k'));

        // It is time to try again, and the row is still held: a reading does not.
        $clock->sleep(CacheBindings::DEFAULT_FAILURE_PAUSE + 1);
        $start = microtime(true);
        $pool->getItem('k');
        $pool->getItem('j');
        $pool->get('a miss', static fn (): string => 'computed');
        self::assertLessThan(0.5, microtime(true) - $start, 'A reading waited for the row.');
    }

    /** The version of the group is held, so the whole group stays, and what is cleared one by one still leaves. */
    #[Test]
    public function afterAClearingOfTheGroupThatWasRefusedTheOthersAreStillCleared(): void
    {
        $clock = new MockClock();
        $pool = GuardedPool::over($this->pool(), new FailurePause(clock: $clock));
        $this->holdTheRowsOf(self::GROUP, ':');
        self::assertFalse($pool->clear());
        self::assertTrue($pool->deleteItem('j'));
        self::assertNull($this->inAnotherProcess('j'));
        self::assertSame('old', $this->inAnotherProcess('k'));

        $this->letTheRowsGo();
        $clock->sleep(CacheBindings::DEFAULT_FAILURE_PAUSE + 1);
        $pool->deleteItem('another');
        self::assertNull($this->inAnotherProcess('k'));
    }

    /** That one still pauses the whole pool: nobody waits for the server once for each entry. */
    #[Test]
    public function aConnectionThatIsLostPausesThePoolAndNothingIsForgotten(): void
    {
        $clock = new MockClock();
        $logger = new RecordingLogger();
        $bound = $this->pool();
        $bound->setLogger($logger);
        $pool = GuardedPool::over($bound, new FailurePause(clock: $clock));
        $this->loseTheDatabase();
        $start = microtime(true);
        self::assertFalse($pool->deleteItems(['k', 'j']));
        self::assertFalse($pool->deleteItem('k'));
        self::assertFalse($pool->clear());
        // WordPress waits for 1 second in each try.
        self::assertLessThan(1.9, microtime(true) - $start, 'Each entry waited for the server.');
        self::assertCount(1, $logger->records);
        self::assertSame('The connection to the database was lost.', $logger->records[0]['context']['exception']->getMessage());
        $this->bringTheDatabaseBack();
        self::assertSame('old', $this->inAnotherProcess('k'));

        $clock->sleep(CacheBindings::DEFAULT_FAILURE_PAUSE + 1);
        $pool->getItem('another');
        self::assertNull($this->inAnotherProcess('k'));
        self::assertNull($this->inAnotherProcess('j'));

        // And a row that is held after that is only a row again.
        self::assertTrue($bound->save($bound->getItem('k')->set('old')));
        $this->holdTheRowsOf(self::GROUP, ':k');
        self::assertFalse($bound->deleteItem('k'));
        self::assertArrayNotHasKey('exception', $logger->records[1]['context']);
    }

    /**
     * It refuses every entry, so none is free to be cleared, and the old values are
     * not read here. It ends with the pause, and the pool is used again.
     *
     * @param Closure(self): Closure $begin makes the database only read, and answers what ends it
     */
    #[Test]
    #[DataProvider('databasesThatOnlyRead')]
    public function aDatabaseThatOnlyReadsPausesThePoolAndNoLongerThanThat(int $number, Closure $begin): void
    {
        $clock = new MockClock();
        $logger = new RecordingLogger();
        $bound = $this->pool();
        $bound->setLogger($logger);
        $pool = GuardedPool::over($bound, new FailurePause(clock: $clock));
        $shown = $GLOBALS['wpdb']->suppress_errors(true);
        $end = $begin($this);

        try {
            self::assertFalse($pool->deleteItem('k'));
            self::assertFalse($pool->getItem('k')->isHit());
        } finally {
            $end();
            $GLOBALS['wpdb']->suppress_errors($shown);
        }

        self::assertSame($number, $logger->records[0]['context']['exception']->getCode());
        self::assertSame('old', $this->inAnotherProcess('k'));
        $clock->sleep(CacheBindings::DEFAULT_FAILURE_PAUSE + 1);
        self::assertFalse($pool->getItem('k')->isHit());
        self::assertNull($this->inAnotherProcess('k'));
        self::assertTrue($pool->save($pool->getItem('k')->set('new')));
        self::assertSame('new', $pool->getItem('k')->get());
        self::assertSame('old', $pool->getItem('j')->get());
        self::assertCount(1, $logger->records);
    }

    /** @return iterable<string, array{int, Closure(self): Closure}> */
    public static function databasesThatOnlyRead(): iterable
    {
        $send = static function (string ...$statements): void {
            global $wpdb;

            foreach ($statements as $statement) {
                $wpdb->query($statement);
            }
        };

        yield 'the session' => [1792, static function () use ($send): Closure {
            $send('SET SESSION TRANSACTION READ ONLY');

            return static fn () => $send('SET SESSION TRANSACTION READ WRITE');
        }];

        yield 'a transaction of other code' => [1792, static function () use ($send): Closure {
            $send('START TRANSACTION READ ONLY');

            return static fn () => $send('COMMIT');
        }];

        yield 'the server' => [1290, static fn (self $test): Closure => $test->makeTheServerOnlyRead()];
    }

    /**
     * The server says each number because it is asked to, with SIGNAL: nothing is
     * really down or full here. Two of them are real in the test before this one.
     */
    #[Test]
    public function theNumberSaysWhetherTheDatabaseAnswers(): void
    {
        global $wpdb;

        $wpdb->suppress_errors(true);

        try {
            foreach ([1040, 1053, 1927, 2002, 2003, 2006, 2013, 2055, 4031, 1290, 1792, 1836, 1021, 1114, 1205, 1213, 1317, 9999] as $number) {
                $wpdb->query("SIGNAL SQLSTATE '45000' SET MYSQL_ERRNO = {$number}, MESSAGE_TEXT = 'x'");

                self::assertNotSame('', $wpdb->last_error);
                self::assertSame(!in_array($number, [1205, 1213, 1317, 9999], true), WpDatabaseError::isDown($wpdb), (string) $number);
            }
        } finally {
            $wpdb->suppress_errors(false);
            $wpdb->query('DO 1');
        }

        self::assertFalse(WpDatabaseError::isDown($wpdb));
    }

    #[Test]
    public function aKeyThatIsNotThereIsNoFailureAndCostsOneStatement(): void
    {
        global $wpdb;

        $logger = new RecordingLogger();
        $pool = $this->pool();
        $pool->setLogger($logger);
        $pool->getItem('k');
        $wpdb->last_error = 'Of a statement before.';
        $before = $wpdb->num_queries;

        self::assertTrue($pool->deleteItem('never'));
        self::assertSame(1, $wpdb->num_queries - $before);
        self::assertSame([], $logger->records);
    }

    /** The detailed log is not said to be off while it is on. */
    #[Test]
    public function theDebugSwitchSaysThatItWasNotTurnedOff(): void
    {
        $switch = new DebugSwitch($this->pool());
        $switch->turnOn('orders', 60);
        $this->holdTheRowsOf(self::GROUP);
        $said = '';

        try {
            $switch->turnOff('orders');
        } catch (MiddagInfrastructureException $failure) {
            $said = $failure->getMessage();
        }

        self::assertSame('The detailed log of "orders" was not turned off: the cache still has it.', $said);
        $this->letTheRowsGo();
        wp_cache_flush();
        self::assertTrue((new DebugSwitch($this->pool()))->isOn('orders'));

        $switch->turnOff('orders');
        self::assertFalse((new DebugSwitch($this->pool()))->isOn('orders'));
    }

    /**
     * Only an administrator may do it, and the user of WordPress is none.
     *
     * @return Closure(): void
     */
    private function makeTheServerOnlyRead(): Closure
    {
        $password = getenv('WORDPRESS_DB_ROOT_PASSWORD');
        [$host, $port, $socket] = $GLOBALS['wpdb']->parse_db_host(DB_HOST);
        $admin = mysqli_init();
        self::assertInstanceOf(mysqli::class, $admin);
        // Not with wpdb: it ends the process, with the code 0, when the password is wrong.
        $isIn = @$admin->real_connect($host, 'root', is_string($password) ? $password : DB_PASSWORD, null, (int) $port, $socket);
        self::assertTrue($isIn, 'This test needs the root of the database (tests/Integration/README.md).');
        // With MySQL an administrator still writes on a server that is only read_only.
        self::assertTrue($admin->query(sprintf('SET GLOBAL %s = 1', str_contains($admin->server_info, 'MariaDB') ? 'read_only' : 'super_read_only')), $admin->error);

        return static function () use ($admin): void {
            $admin->query('SET GLOBAL read_only = 0');
            $admin->close();
        };
    }

    private function pool(): WpObjectCacheAdapter
    {
        return new WpObjectCacheAdapter(self::GROUP);
    }

    /** What WordPress keeps in the memory of this request is not there in another one. */
    private function inAnotherProcess(string $key): mixed
    {
        wp_cache_flush();

        return $this->pool()->getItem($key)->get();
    }
}
