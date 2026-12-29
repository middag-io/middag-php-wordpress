<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Cases\Line;

use Middag\Framework\Tests\Cases\TemporaryProject;
use Middag\WordPress\Bus\MessengerConsole;
use Middag\WordPress\Tests\Cases\Host\ActionQueue;
use Middag\WordPress\Tests\Cases\Host\CaseKernel;
use Middag\WordPress\Tests\Cases\Host\FrameworkCases;
use Middag\WordPress\Tests\Cases\Host\Plugin;
use Middag\WordPress\Tests\Cases\Host\WordPressTestCase;

/** @internal */
final class LineCasesTest extends WordPressTestCase
{
    private ?TemporaryProject $project = null;

    protected function tearDown(): void
    {
        $this->project?->remove();
        parent::tearDown();
    }

    protected static function set(): string
    {
        return 'line';
    }

    protected static function known(): array
    {
        return self::ofTheFramework('w10');
    }

    protected static function more(array $options): Plugin
    {
        return new Plugin('', entries: [MessengerConsole::class], wire: static function (CaseKernel $kernel): void {
            ActionQueue::listen($kernel, 90);
        });
    }

    protected function adapter(array $suite, array $case, string $path): LineAdapter
    {
        $this->project = TemporaryProject::from(FrameworkCases::folder() . '/Queue/App');

        return new LineAdapter($this->project->directory);
    }
}
