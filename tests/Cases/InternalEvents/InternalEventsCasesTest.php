<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Cases\InternalEvents;

use Middag\Framework\Tests\Cases\TemporaryProject;
use Middag\WordPress\Tests\Cases\Host\ActionQueue;
use Middag\WordPress\Tests\Cases\Host\CaseKernel;
use Middag\WordPress\Tests\Cases\Host\FrameworkCases;
use Middag\WordPress\Tests\Cases\Host\Plugin;
use Middag\WordPress\Tests\Cases\Host\WordPressTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/** @internal */
final class InternalEventsCasesTest extends WordPressTestCase
{
    private TemporaryProject $project;

    protected function setUp(): void
    {
        parent::setUp();
        $this->project = TemporaryProject::from(FrameworkCases::folder() . '/InternalEvents/App');
    }

    protected function tearDown(): void
    {
        $this->project->remove();
        parent::tearDown();
    }

    #[Test]
    #[DataProvider('cases')]
    public function theLibraryDoesWhatTheCaseSays(string $id, string $path): void
    {
        // Who develops has WP_DEBUG, a constant of the process: s12 runs in another one that has it.
        if ($id === 's12' && !WP_DEBUG) {
            $root = dirname(__DIR__, 3);
            exec('CASES_DEBUG=1 ' . implode(' ', array_map(escapeshellarg(...), [PHP_BINARY, "{$root}/vendor/bin/phpunit", '--configuration', __DIR__ . '/../phpunit.xml', '--filter', '"s12"', __FILE__])) . ' 2>&1', $lines, $code);
            self::assertSame(0, $code, implode("\n", $lines));

            return;
        }

        parent::theLibraryDoesWhatTheCaseSays($id, $path);
    }

    protected static function set(): string
    {
        return 'internal-events';
    }

    protected static function known(): array
    {
        return self::ofTheFramework('s13');
    }

    protected static function more(array $options): Plugin
    {
        return new Plugin('', wire: static function (CaseKernel $kernel): void {
            ActionQueue::listen($kernel, 300);
        });
    }

    protected function adapter(array $suite, array $case, string $path): InternalEventsAdapter
    {
        return new InternalEventsAdapter($this->project->directory);
    }
}
