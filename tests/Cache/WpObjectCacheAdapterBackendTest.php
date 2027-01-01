<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Cache;

use Middag\WordPress\Cache\WpObjectCacheAdapter;
use Middag\WordPress\Exception\WordPressAdapterException;
use Middag\WordPress\Tests\Bus\Fixture\RecordingLogger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionMethod;
use wpdb;

/**
 * @internal
 */
final class WpObjectCacheAdapterBackendTest extends WpCacheTestCase
{
    #[Test]
    public function choosesBackendOnceByExtObjectCache(): void
    {
        // With a drop-in: wp_cache_* in the group, no transient.
        $this->useDropIn(true);
        $pool = new WpObjectCacheAdapter('acme');

        $item = $pool->getItem('k')->set('v');
        $pool->save($item);

        self::assertSame('v', $pool->getItem('k')->get());
        self::assertArrayHasKey('acme', $GLOBALS['__wp_test_object_cache']);
        self::assertNotEmpty($GLOBALS['__wp_test_object_cache']['acme']);
        self::assertSame([], $GLOBALS['__wp_test_transients'] ?? []);

        // The answer is read once and kept for the life of the pool.
        $GLOBALS['__wp_test_ext_object_cache'] = false;
        $pool->save($pool->getItem('k2')->set('w'));
        self::assertSame('w', $pool->getItem('k2')->get());
        self::assertSame([], $GLOBALS['__wp_test_transients'] ?? []);
        self::assertSame(1, $GLOBALS['__wp_test_ext_object_cache_calls']);

        // Without a drop-in: transients named <group>_<id>, and the plain object cache is never used.
        $this->useDropIn(false);
        $GLOBALS['__wp_test_object_cache'] = [];
        $transients = new WpObjectCacheAdapter('acme');
        $transients->save($transients->getItem('k')->set('v'));

        self::assertSame('v', $transients->getItem('k')->get());
        self::assertSame([], $GLOBALS['__wp_test_object_cache']);
        self::assertNotEmpty($GLOBALS['__wp_test_transients']);
        foreach (array_keys($GLOBALS['__wp_test_transients']) as $name) {
            self::assertStringStartsWith('acme_', $name);
        }

        $GLOBALS['__wp_test_ext_object_cache'] = true;
        self::assertSame('v', $transients->getItem('k')->get());
        self::assertSame([], $GLOBALS['__wp_test_object_cache']);
    }

    #[Test]
    #[DataProvider('backends')]
    public function aPoolReadsWhatAnotherInstanceOfTheSameGroupWrote(bool $persistent): void
    {
        $this->useDropIn($persistent);

        $first = new WpObjectCacheAdapter('acme', 'ns');
        $first->save($first->getItem('k')->set(['a' => 1]));

        $second = new WpObjectCacheAdapter('acme', 'ns');

        self::assertTrue($second->hasItem('k'));
        self::assertSame(['a' => 1], $second->getItem('k')->get());

        $second->deleteItem('k');
        self::assertFalse($first->hasItem('k'));
    }

    #[Test]
    public function aServerThatIsOffIsAFailureAndAnEntryThatIsNotThereIsNot(): void
    {
        $this->useDropIn(true);
        $logger = new RecordingLogger();
        $pool = new WpObjectCacheAdapter('acme');
        $pool->setLogger($logger);

        self::assertTrue($pool->deleteItem('absent'));
        self::assertFalse($pool->getItem('absent')->isHit());
        self::assertSame([], $logger->records);

        $GLOBALS['__wp_test_object_cache_off'] = true;

        try {
            self::assertFalse($pool->deleteItem('k'));
            self::assertFalse($pool->getItem('k')->isHit());
            self::assertNotSame([], $logger->records, 'the pool says that its server failed, as the pools of Symfony do');
        } finally {
            unset($GLOBALS['__wp_test_object_cache_off']);
        }
    }

    #[Test]
    public function aReadingWithTheServerOffIsAFailureAndNotAnEntryThatIsNotThere(): void
    {
        $this->useDropIn(true);
        $logger = new RecordingLogger();
        $pool = new WpObjectCacheAdapter('acme');
        $pool->setLogger($logger);
        $GLOBALS['__wp_test_object_cache_off'] = true;

        try {
            self::assertFalse($pool->getItem('k')->isHit());
            $causes = array_map(static fn (array $record): string => ($record['context']['exception'] ?? null) instanceof WordPressAdapterException ? $record['context']['exception']->getMessage() : '', $logger->records);
            self::assertContains('The object cache does not answer.', $causes);
        } finally {
            unset($GLOBALS['__wp_test_object_cache_off']);
        }
    }

    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function aClearWithTheServerOffAnswersFalse(bool $answeredBefore): void
    {
        $this->useDropIn(true);
        $logger = new RecordingLogger();
        $pool = new WpObjectCacheAdapter('acme');
        $pool->setLogger($logger);

        if ($answeredBefore) {
            self::assertFalse($pool->getItem('k')->isHit());
            self::assertTrue($pool->clear());
        }

        $GLOBALS['__wp_test_object_cache_off'] = true;

        try {
            self::assertFalse($pool->clear());
            self::assertNotSame([], $logger->records);
        } finally {
            unset($GLOBALS['__wp_test_object_cache_off']);
        }
    }

    #[Test]
    public function aReadingThatFindsNothingAsksTheServerOnceInTheRequest(): void
    {
        $this->useDropIn(true);
        $pool = new WpObjectCacheAdapter('acme');
        $pool->hasItem('first');
        $kept = $GLOBALS['__wp_test_object_cache']['acme'] ?? [];
        self::assertNotSame([], $kept);
        $GLOBALS['__wp_test_object_cache']['acme'] = [];

        for ($i = 0; $i < 50; ++$i) {
            self::assertFalse($pool->hasItem('k' . $i));
        }

        self::assertArrayNotHasKey('~answers', $GLOBALS['__wp_test_object_cache']['acme']);
    }

    /** WordPress remembers what was not there, and another request may have written it since. */
    #[Test]
    public function aTransientThatWasMissingIsLookedForAgain(): void
    {
        $this->useDropIn(false);
        $pool = new WpObjectCacheAdapter('acme');

        foreach (['_transient_', '_transient_timeout_'] as $prefix) {
            $GLOBALS['__wp_test_object_cache']['options']['notoptions'] = [$prefix . 'acme_' . $this->idOf($pool, 'k') => true, 'other' => true];

            self::assertFalse($pool->hasItem('k'));

            self::assertSame(['other' => true], $GLOBALS['__wp_test_object_cache']['options']['notoptions'], $prefix);
        }
    }

    /** While WordPress is installed, a transient is only in memory, and the last error is of something else. */
    #[Test]
    public function theLastErrorIsNotOfATransientWhileWordPressIsInstalled(): void
    {
        $this->useDropIn(false);
        $GLOBALS['wpdb'] = new wpdb();
        $GLOBALS['__wp_test_transient_delete_refused'] = true;
        $pool = new WpObjectCacheAdapter('acme');

        try {
            self::assertFalse($pool->deleteItem('k'));
            $GLOBALS['__wp_test_installing'] = true;
            self::assertTrue($pool->deleteItem('k'));
        } finally {
            unset($GLOBALS['__wp_test_transient_delete_refused'], $GLOBALS['__wp_test_installing']);
        }
    }

    private function idOf(WpObjectCacheAdapter $pool, string $key): string
    {
        return (string) (new ReflectionMethod($pool, 'getId'))->invoke($pool, $key);
    }
}
