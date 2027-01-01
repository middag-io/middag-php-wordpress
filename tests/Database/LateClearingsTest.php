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

use Closure;
use Middag\WordPress\Database\LateClearings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use wpdb;

/**
 * What waits for the end of a transaction of other code. The use of it, with two
 * connections, is in `tests/Integration/Database/CacheInATransactionOfOtherCodeTest`.
 *
 * @internal
 */
final class LateClearingsTest extends TestCase
{
    /** @var list<string> */
    private array $ran = [];

    private string $log;

    private false|string $before;

    protected function setUp(): void
    {
        $GLOBALS['__wp_test_actions'] = [];
        $this->log = (string) tempnam(sys_get_temp_dir(), 'late');
        $this->before = ini_set('error_log', $this->log);
    }

    protected function tearDown(): void
    {
        ini_set('error_log', (string) $this->before);
        unlink($this->log);
        $GLOBALS['__wp_test_actions'] = [];
    }

    #[Test]
    public function theSameClearingWaitsOnceAndRunsOnce(): void
    {
        $late = new LateClearings(new wpdb());
        $late->keep([]);
        self::assertSame([], $GLOBALS['__wp_test_actions'], 'nothing waits, so nothing is hooked');

        foreach ([1, 2, 3] as $ignored) {
            $late->keep(['prices' => $this->clear('prices'), 'names' => $this->clear('names')]);
        }

        self::assertCount(1, $GLOBALS['__wp_test_actions']['shutdown']);
        self::assertSame(PHP_INT_MAX, $GLOBALS['__wp_test_actions']['shutdown'][0]['priority'], 'after whoever ends the transaction there');
        $late->run();
        $late->run();

        self::assertSame(['prices', 'names'], $this->ran);
    }

    #[Test]
    public function oneThatFailsStopsNoOtherAndIsInTheLog(): void
    {
        $late = new LateClearings(new wpdb());
        $late->keep(['bad' => static fn (): never => throw new RuntimeException('the cache is down'), 'good' => $this->clear('good')]);
        $late->run();

        self::assertSame(['good'], $this->ran);
        self::assertStringContainsString('the cache is down', (string) file_get_contents($this->log));
    }

    /**
     * At the last hook of the request they run, and stay for the last function of the
     * process when a transaction may still be open.
     */
    #[Test]
    #[DataProvider('ends')]
    public function theyStayForTheLastFunctionWhileATransactionMayBeOpen(wpdb $wpdb, int $times): void
    {
        $late = new LateClearings($wpdb);
        $late->keep(['prices' => $this->clear('prices')]);
        ($GLOBALS['__wp_test_actions']['shutdown'][0]['callback'])();
        self::assertSame(['prices'], $this->ran);

        // What the function of the end of the process does.
        $late->run();
        self::assertCount($times, $this->ran);
    }

    /** @return iterable<string, array{wpdb, int}> */
    public static function ends(): iterable
    {
        yield 'none is open' => [new wpdb(), 1];

        $open = new wpdb();
        $open->open_elsewhere = true;

        yield 'one is open' => [$open, 2];

        yield 'the server does not say' => [new class extends wpdb {
            public function query(string $query): bool
            {
                $this->last_error = 'Server shutdown in progress';

                return false;
            }
        }, 2];
    }

    /** A worker where `autocommit` is off never sees the end. */
    #[Test]
    public function theListHasALimit(): void
    {
        $late = new LateClearings(new wpdb());

        for ($i = 0; $i <= LateClearings::MOST; ++$i) {
            self::assertSame([], $this->ran);
            $late->keep(['key ' . $i => $this->clear('key ' . $i)]);
        }

        self::assertCount(LateClearings::MOST + 1, $this->ran);
        self::assertStringContainsString('too many clearings', (string) file_get_contents($this->log));
        $late->run();
        self::assertCount(LateClearings::MOST + 1, $this->ran, 'nothing waits any more');
    }

    /** @return Closure(): void */
    private function clear(string $name): Closure
    {
        return function () use ($name): void {
            $this->ran[] = $name;
        };
    }
}
