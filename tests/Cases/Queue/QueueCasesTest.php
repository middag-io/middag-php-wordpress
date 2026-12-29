<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Cases\Queue;

use Middag\Framework\Tests\Cases\Known;
use Middag\Framework\Tests\Cases\Outcome;
use Middag\Framework\Tests\Cases\TemporaryProject;
use Middag\WordPress\Bus\MessengerConsole;
use Middag\WordPress\Tests\Cases\Host\ActionQueue;
use Middag\WordPress\Tests\Cases\Host\CaseKernel;
use Middag\WordPress\Tests\Cases\Host\FrameworkCases;
use Middag\WordPress\Tests\Cases\Host\Plugin;
use Middag\WordPress\Tests\Cases\Host\WordPressTestCase;

/** @internal */
final class QueueCasesTest extends WordPressTestCase
{
    private TemporaryProject $project;

    private mixed $exceptionHandler;

    private mixed $errorHandler;

    protected function setUp(): void
    {
        parent::setUp();
        $this->exceptionHandler = get_exception_handler();
        $this->errorHandler = get_error_handler();
        $this->project = TemporaryProject::from(FrameworkCases::folder() . '/Queue/App');
    }

    protected function tearDown(): void
    {
        // A worker that died never puts back the handlers that its console set.
        while (get_exception_handler() !== $this->exceptionHandler && get_exception_handler() !== null) {
            restore_exception_handler();
        }

        while (get_error_handler() !== $this->errorHandler && get_error_handler() !== null) {
            restore_error_handler();
        }

        $this->project->remove();
        parent::tearDown();
    }

    protected static function set(): string
    {
        return 'queue';
    }

    protected static function known(): array
    {
        return [
            'q49' => new Known(Outcome::Fails, 'By decision, a type is named once in the log of each process, and the turn that finds the lost work is another process than the one of the failure. So it names the type again. It says that the work may have run, as the case asks.', [5 => ['warned']]),
        ];
    }

    protected static function more(array $options): Plugin
    {
        return new Plugin('', entries: [MessengerConsole::class], wire: static function (CaseKernel $kernel): void {
            // The time of every type of the cases, and the margin.
            ActionQueue::listen($kernel, 90);
        });
    }

    protected function adapter(array $suite, array $case, string $path): QueueAdapter
    {
        return new QueueAdapter($suite, $this->project->directory);
    }
}
