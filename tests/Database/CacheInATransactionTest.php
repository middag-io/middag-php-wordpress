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

use Middag\Framework\Cache\CacheBindings;
use Middag\Framework\Database\AfterCommitQueue;
use Middag\WordPress\Database\AfterCommit;
use Middag\WordPress\Database\WpdbConnectionAdapter;
use Middag\WordPress\Database\WpTableNames;
use Middag\WordPress\Database\WpTransactionManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Contracts\Cache\CacheInterface;
use Throwable;
use wpdb;

/**
 * What a transaction computed and then undid is never read from the cache.
 *
 * @internal
 */
#[CoversClass(AfterCommit::class)]
#[CoversClass(WpdbConnectionAdapter::class)]
final class CacheInATransactionTest extends TestCase
{
    private wpdb $wpdb;

    private CacheInterface $cache;

    protected function setUp(): void
    {
        $this->wpdb = new wpdb();
        $builder = new ContainerBuilder();
        $builder->register('wpdb', wpdb::class)->setSynthetic(true);
        $builder->register(CacheBindings::SERVICE_ID, ArrayAdapter::class);
        $builder->register(AfterCommitQueue::class, AfterCommitQueue::class)
            ->setFactory([AfterCommit::class, 'queue'])
            ->setArguments([new Reference('wpdb')]);
        CacheBindings::register($builder, null, 'test');
        $builder->getAlias(CacheInterface::class)->setPublic(true);
        $builder->compile();
        $builder->set('wpdb', $this->wpdb);
        $cache = $builder->get(CacheInterface::class);
        self::assertInstanceOf(CacheInterface::class, $cache);
        $this->cache = $cache;
    }

    #[Test]
    public function aValueOfATransactionThatWasUndoneIsNotKept(): void
    {
        $this->manager('acme_')->executeGraceful(function (): never {
            $this->read('undone');

            throw new RuntimeException('undo');
        });

        self::assertSame('real', $this->read('real'));
        self::assertSame('real', $this->read('later'), 'the cache works again after the transaction');
    }

    #[Test]
    public function aPluginInsideTheTransactionOfAnotherOneKeepsNothingEither(): void
    {
        $this->manager('acme_')->executeGraceful(function (): never {
            $this->manager('other_')->executeAtomic(fn (): string => $this->read('undone'));
            $this->read('undone too');

            throw new RuntimeException('undo');
        });

        self::assertSame('real', $this->read('real'));
    }

    #[Test]
    public function whatWasForgottenInTheTransactionIsForgottenAfterTheCommit(): void
    {
        $this->read('old');
        $seen = null;
        $manager = $this->manager('acme_');

        $manager->executeAtomic(function () use ($manager, &$seen): void {
            $this->cache->delete('price');
            $manager->afterCommit(function () use (&$seen): void {
                $seen = $this->read('new');
            });
        });

        self::assertSame('new', $seen, 'a work after the commit reads the cache as the commit left it');
        self::assertSame('new', $this->read('later'));
    }

    /**
     * Inside a transaction that other code opened, a work of `afterCommit()` is
     * dropped. The clearing of the cache does not go by that list, and is never lost.
     */
    #[Test]
    #[DataProvider('insideATransactionOfOtherCode')]
    public function whatWasForgottenInsideATransactionOfOtherCodeIsForgotten(bool $inOurs): void
    {
        $this->read('old');
        $this->wpdb->open_elsewhere = true;
        $ran = false;
        $manager = $this->manager('acme_');
        $work = function () use ($manager, &$ran): void {
            $this->cache->delete('price');
            $manager->afterCommit(static function () use (&$ran): void {
                $ran = true;
            });
        };

        $inOurs ? $manager->executeAtomic($work) : $work();

        self::assertFalse($ran);
        self::assertSame('new', $this->read('new'));
    }

    /** @return iterable<string, array{bool}> */
    public static function insideATransactionOfOtherCode(): iterable
    {
        yield 'in a transaction() of the plugin, at its end' => [true];

        yield 'outside one, at once' => [false];
    }

    #[Test]
    public function aCommitThatFailsLeavesTheCacheWorking(): void
    {
        $wpdb = new class extends wpdb {
            public function query(string $query): bool|int
            {
                if ($this->answers($query, $answer)) {
                    return $answer;
                }

                return $query === 'COMMIT' ? false : parent::query($query);
            }
        };
        $failed = (new WpTransactionManager(new WpdbConnectionAdapter($wpdb, new WpTableNames($wpdb, 'acme_')), new NullLogger()))
            ->executeGraceful(static fn (): null => null);

        self::assertInstanceOf(Throwable::class, $failed);
        self::assertFalse(AfterCommit::queue($wpdb)->isOpen());
    }

    private function read(string $value): string
    {
        return $this->cache->get('price', static fn (): string => $value);
    }

    private function manager(string $prefix): WpTransactionManager
    {
        return new WpTransactionManager(new WpdbConnectionAdapter($this->wpdb, new WpTableNames($this->wpdb, $prefix)), new NullLogger());
    }
}
