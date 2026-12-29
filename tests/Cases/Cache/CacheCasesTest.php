<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Cases\Cache;

use Middag\Framework\Tests\Cases\Known;
use Middag\Framework\Tests\Cases\Outcome;
use Middag\Framework\Tests\Cases\TemporaryProject;
use Middag\WordPress\Tests\Cases\Host\FrameworkCases;
use Middag\WordPress\Tests\Cases\Host\WordPressTestCase;

/** @internal */
final class CacheCasesTest extends WordPressTestCase
{
    private ?TemporaryProject $project = null;

    protected function tearDown(): void
    {
        $this->project?->remove();
        parent::tearDown();
    }

    public static function cases(): iterable
    {
        foreach (parent::cases() as $name => [$id, $path]) {
            // The table is of the database, that these take as working, and the cache server of the test is in one process.
            $elsewhere = $path === 'with a cache server' ? ['k30'] : ['k26', 'k27', 'k28', 'k29'];

            if (!in_array($id, $elsewhere, true)) {
                yield $name => [$id, $path];
            }
        }
    }

    protected static function set(): string
    {
        return 'cache';
    }

    protected static function known(): array
    {
        return self::ofTheFramework('k06', 'k21', 'k22') + [
            'k27' => new Known(Outcome::Fails, 'Two waits, and not one: a cache server of WordPress that is down answers false, as for an entry that is not there, so the pool asks a second time to know. After that nobody waits, until the pause ends.', [3 => ['waited_for_cache']]),
        ];
    }

    protected static function paths(): array
    {
        return ['with a cache server', 'with the options table'];
    }

    protected function adapter(array $suite, array $case, string $path): CacheAdapter
    {
        $this->project = TemporaryProject::from(FrameworkCases::folder() . '/Cache/App');

        return new CacheAdapter($suite, $case, $this->project->directory, $path === 'with a cache server');
    }
}
