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
use Middag\WordPress\Cache\WpObjectCacheAdapter;
use Middag\WordPress\Database\AfterCommit;
use Middag\WordPress\Database\WpdbConnectionAdapter;
use Middag\WordPress\Database\WpTableNames;
use Middag\WordPress\Database\WpTransactionManager;
use Middag\WordPress\Tests\Bus\Fixture\RecordingLogger;
use Middag\WordPress\Tests\Integration\Cache\HoldsTheRowsOfAGroup;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Filesystem\Filesystem;
use wpdb;

/**
 * Inside a transaction of other code our work clears the cache before that code
 * commits. Another request, on a second connection, reads in between and puts the
 * old value back in a cache that is not in the database, such as the object cache.
 *
 * @internal
 */
final class CacheInATransactionOfOtherCodeTest extends TestCase
{
    use HoldsTheRowsOfAGroup;

    private wpdb $wpdb;

    private wpdb $second;

    private ArrayAdapter $shared;

    private GuardedPool $cache;

    private GuardedPool $cacheOfTheOther;

    private WpdbConnectionAdapter $connection;

    private WpTransactionManager $manager;

    protected function setUp(): void
    {
        $this->wpdb = $GLOBALS['wpdb'];
        $this->second = new wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
        $this->second->query("DROP TABLE IF EXISTS {$this->table()}");
        $this->second->query("CREATE TABLE {$this->table()} (price VARCHAR(20) NOT NULL) ENGINE=InnoDB");
        $this->second->query("INSERT INTO {$this->table()} VALUES ('old')");
        $this->shared = new ArrayAdapter();
        $this->cache = GuardedPool::over($this->shared, transaction: new OpenTransaction(fn (): AfterCommitQueue => AfterCommit::queue($this->wpdb)));
        $this->cacheOfTheOther = GuardedPool::over($this->shared);
        $this->connection = new WpdbConnectionAdapter($this->wpdb, new WpTableNames($this->wpdb, 'late_'));
        $this->manager = new WpTransactionManager($this->connection, new NullLogger());
        self::assertSame('old', $this->anotherRequestReads());
    }

    protected function tearDown(): void
    {
        $this->wpdb->query('ROLLBACK');
        $this->second->query("DROP TABLE IF EXISTS {$this->table()}");
        remove_filter('query', [$this->second, 'remove_placeholder_escape'], 0);
        $this->second->close();
    }

    /**
     * @param Closure(self): mixed $next
     */
    #[Test]
    #[DataProvider('nextQuestions')]
    public function theOldValueThatCameBackLeavesAfterTheirCommit(Closure $next): void
    {
        $this->wpdb->query('START TRANSACTION');
        $this->manager->executeAtomic($this->change(...));
        self::assertSame('old', $this->anotherRequestReads(), 'their transaction is open');
        // Another work of ours, while it is still open, loses nothing.
        $this->manager->executeAtomic(static fn (): null => null);
        $this->wpdb->query('COMMIT');

        $next($this);

        self::assertSame('new', $this->anotherRequestReads());
    }

    /** @return iterable<string, array{Closure(self): mixed}> */
    public static function nextQuestions(): iterable
    {
        yield 'the next transaction()' => [static fn (self $test): mixed => $test->manager->executeAtomic(static fn (): null => null)];

        yield 'the next afterCommit()' => [static function (self $test): void {
            $test->manager->afterCommit(static function (): void {});
        }];
    }

    /** A plain write, and no `transaction()` of ours around it. */
    #[Test]
    #[DataProvider('nextQuestions')]
    public function theSameHoldsForAClearingOutsideAnyWorkOfOurs(Closure $next): void
    {
        $this->wpdb->query('START TRANSACTION');
        $this->change();
        self::assertSame('old', $this->anotherRequestReads(), 'their transaction is open');
        $this->wpdb->query('COMMIT');

        $next($this);

        self::assertSame('new', $this->anotherRequestReads());
    }

    #[Test]
    public function theServerIsAskedOnceForEachClearingAndForNothingElseOfTheCache(): void
    {
        $asked = 0;
        $watch = static function (string $query) use (&$asked): string {
            $asked += (int) str_starts_with($query, 'SAVEPOINT middaglib_ask');

            return $query;
        };
        add_filter('query', $watch);

        try {
            $this->cache->get('price', static fn (): string => 'kept');
            $this->cache->get('another', static fn (): string => 'computed');
            $this->cache->save($this->cache->getItem('third')->set('stored'));
            $this->cache->deleteItems([]);
            self::assertSame(0, $asked);

            $this->cache->deleteItem('price');
            $this->cache->deleteItems(['another', 'third']);
            self::assertSame(2, $asked);
        } finally {
            remove_filter('query', $watch);
        }
    }

    /** An inner part of another plugin, and a failure of ours that they go past. */
    #[Test]
    public function aNestedClearingIsNotForgottenAndAnUndoneOneDoesNoHarm(): void
    {
        $this->wpdb->query('START TRANSACTION');
        $this->manager->executeAtomic(fn (): mixed => $this->manager->executeAtomic($this->change(...)));
        $this->manager->executeGraceful(function (): never {
            $this->cache->deleteItem('another');

            throw new RuntimeException('ours');
        });
        self::assertSame('old', $this->anotherRequestReads());
        $this->wpdb->query('COMMIT');
        $this->manager->executeAtomic(static fn (): null => null);

        self::assertSame('new', $this->anotherRequestReads());
    }

    /**
     * What `UPGRADING.md` says: clear the cache directly. A clearing inside
     * `afterCommit()` is a work like any other, and does not run there.
     */
    #[Test]
    public function aClearingIsCalledDirectlyAndNotInAfterCommit(): void
    {
        foreach (['directly' => 'new', 'in afterCommit()' => 'old'] as $how => $expected) {
            $this->second->query("UPDATE {$this->table()} SET price = 'old'");
            $this->shared->clear();
            $this->anotherRequestReads();
            $this->wpdb->query('START TRANSACTION');
            $this->manager->executeAtomic(function () use ($how): void {
                $this->connection->execute("UPDATE {$this->table()} SET price = 'new'");
                $clear = function (): void {
                    $this->cache->deleteItem('price');
                };
                $how === 'directly' ? $clear() : $this->manager->afterCommit($clear);
            });
            $this->anotherRequestReads();
            $this->wpdb->query('COMMIT');
            $this->manager->executeAtomic(static fn (): null => null);

            self::assertSame($expected, $this->anotherRequestReads(), $how);
        }
    }

    /** Our own transaction sends nothing more, and clears once. */
    #[Test]
    public function withoutATransactionOfOtherCodeNothingIsAskedOrClearedAgain(): void
    {
        $sent = [];
        $watch = static function (string $query) use (&$sent): string {
            $sent[] = (string) preg_replace('/_[0-9a-f]{8}$/', '', $query);

            return $query;
        };
        add_filter('query', $watch);
        $this->manager->executeAtomic($this->change(...));
        remove_filter('query', $watch);
        $cleared = 0;
        $this->manager->executeAtomic(function () use (&$cleared): void {
            AfterCommit::queue($this->wpdb)->addFirst(static function () use (&$cleared): void {
                ++$cleared;
            }, 'counted');
        });
        $this->manager->executeAtomic(static fn (): null => null);
        self::assertSame(1, $cleared);

        self::assertSame(['SAVEPOINT middaglib_ask', 'RELEASE SAVEPOINT middaglib_ask', 'START TRANSACTION', 'SAVEPOINT wp_adapter_sp_0', "UPDATE {$this->table()} SET price = 'new'", 'RELEASE SAVEPOINT wp_adapter_sp_0', 'COMMIT'], array_values(array_filter($sent, static fn (string $sql): bool => !str_starts_with($sql, 'SELECT'))));
        self::assertSame('new', $this->anotherRequestReads());
    }

    /** The database keeps one row: that is in the log, and the others of the same cache and of another one are cleared. */
    #[Test]
    public function aSecondClearingThatTheDatabaseRefusesIsInTheLogAndStopsNoOther(): void
    {
        $external = wp_using_ext_object_cache(false);
        $logger = new RecordingLogger();
        $refused = new WpObjectCacheAdapter('late_refused');
        $refused->setLogger($logger);
        $guarded = GuardedPool::over($refused, transaction: new OpenTransaction(fn (): AfterCommitQueue => AfterCommit::queue($this->wpdb)));

        try {
            $this->wpdb->query('START TRANSACTION');
            $this->manager->executeAtomic(function () use ($guarded): void {
                $guarded->deleteItem('name');
                $guarded->deleteItem('free');
                $this->change();
            });
            self::assertSame('old', $this->anotherRequestReads());
            $this->wpdb->query('COMMIT');
            self::assertSame([], $logger->records);
            $back = new WpObjectCacheAdapter('late_refused');
            self::assertTrue($back->save($back->getItem('name')->set('old')));
            self::assertTrue($back->save($back->getItem('free')->set('old')));
            $this->holdTheRowsOf('late_refused', ':name');

            $this->manager->executeAtomic(static fn (): null => null);

            self::assertCount(1, $logger->records);
            self::assertStringContainsString('Lock wait timeout exceeded', $logger->records[0]['message']);
            wp_cache_flush();
            $read = new WpObjectCacheAdapter('late_refused');
            self::assertTrue($read->hasItem('name'));
            self::assertFalse($read->hasItem('free'));
            self::assertSame('new', $this->anotherRequestReads());
        } finally {
            $this->letTheRowsGo();
            (new WpObjectCacheAdapter('late_refused'))->clear();
            wp_using_ext_object_cache($external);
        }
    }

    /** A process of its own, to its real end, over a cache in files. */
    #[Test]
    #[DataProvider('endsOfTheRequest')]
    public function atTheEndOfTheRequestNothingOldStays(string $when, string $saved, string $inOurs): void
    {
        $directory = sys_get_temp_dir() . '/middaglib-late-' . bin2hex(random_bytes(6));
        $process = proc_open([PHP_BINARY, __DIR__ . '/Fixture/late-commit.php', $directory, $this->table(), $when, $inOurs], [['file', '/dev/null', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $said = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        proc_close($process);

        try {
            self::assertStringContainsString('another request read old', $said);
            self::assertSame($when === 'function', str_contains($said, 'and once more old'), $said);
            self::assertSame($saved, $this->second->get_var("SELECT price FROM {$this->table()}"));
            $item = (new FilesystemAdapter('', 0, $directory))->getItem('price');
            self::assertContains($item->isHit() ? $item->get() : $saved, [$saved], 'the cache has the value of the database, or nothing');
        } finally {
            (new Filesystem())->remove($directory);
        }
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function endsOfTheRequest(): iterable
    {
        foreach (['in our work' => 'yes', 'outside it' => 'no'] as $where => $inOurs) {
            yield $where . ', they commit before it' => ['before', 'new', $inOurs];

            yield $where . ', they commit in the last hook of WordPress' => ['hook', 'new', $inOurs];

            yield $where . ', they commit in a function of the end of the process' => ['function', 'new', $inOurs];

            yield $where . ', nobody commits, and the server undoes it' => ['never', 'old', $inOurs];
        }
    }

    private function change(): void
    {
        $this->connection->execute("UPDATE {$this->table()} SET price = 'new'");
        $this->cache->deleteItem('price');
    }

    private function anotherRequestReads(): string
    {
        return $this->cacheOfTheOther->get('price', fn (): string => (string) $this->second->get_var("SELECT price FROM {$this->table()}"));
    }

    private function table(): string
    {
        return $this->wpdb->prefix . 'late_prices';
    }
}
