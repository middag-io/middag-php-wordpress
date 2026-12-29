<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Cases\Signal;

use Middag\Framework\Tests\Cases\TemporaryProject;
use Middag\WordPress\Tests\Cases\Host\ActionQueue;
use Middag\WordPress\Tests\Cases\Host\CaseKernel;
use Middag\WordPress\Tests\Cases\Host\FrameworkCases;
use Middag\WordPress\Tests\Cases\Host\Plugin;
use Middag\WordPress\Tests\Cases\Host\WordPressTestCase;

/** @internal */
final class SignalCasesTest extends WordPressTestCase
{
    private ?TemporaryProject $project = null;

    protected function tearDown(): void
    {
        $this->project?->remove();
        parent::tearDown();
    }

    protected static function set(): string
    {
        return 'signal';
    }

    protected static function known(): array
    {
        return [];
    }

    protected static function more(array $options): Plugin
    {
        return new Plugin('', wire: static function (CaseKernel $kernel): void {
            ActionQueue::listen($kernel, 300);
        });
    }

    protected function adapter(array $suite, array $case, string $path): SignalAdapter
    {
        $this->project = TemporaryProject::from(FrameworkCases::folder() . '/Signal/App');

        return new SignalAdapter($suite, $this->project->directory);
    }
}
