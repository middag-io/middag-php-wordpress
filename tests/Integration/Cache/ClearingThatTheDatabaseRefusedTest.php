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
use Middag\WordPress\Exception\WordPressDatabaseException;
use Middag\WordPress\Tests\Bus\Fixture\RecordingLogger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Clock\MockClock;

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

        $causes = array_values(array_filter(array_map(static fn (array $record): mixed => $record['context']['exception'] ?? null, $logger->records)));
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
        $pool->getItem('another');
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
