<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Cases\Console;

use Middag\Framework\Tests\Cases\Known;
use Middag\Framework\Tests\Cases\Outcome;
use Middag\Framework\Tests\Cases\TemporaryProject;
use Middag\WordPress\Tests\Cases\Host\WordPressTestCase;

/** @internal */
final class ConsoleCasesTest extends WordPressTestCase
{
    private TemporaryProject $project;

    protected function setUp(): void
    {
        parent::setUp();
        $this->project = TemporaryProject::from(__DIR__ . '/../Host/plugin');
        mkdir($this->project->directory . '/src');
        array_map(fn (string $file): bool => copy($file, $this->project->directory . '/src/' . basename($file)), glob(__DIR__ . '/App/src/*.php') ?: []);
    }

    protected function tearDown(): void
    {
        $this->project->remove();
        parent::tearDown();
    }

    protected static function set(): string
    {
        return 'console';
    }

    protected static function known(): array
    {
        return [
            'c06' => new Known(Outcome::NotHere, 'The question is the one of the command that stands for the one of the case, which Symfony writes: it asks for each message, and says no number and no customer. That a no erases nothing, and a yes erases, is checked.', [1 => ['asked']]),
        ];
    }

    protected function adapter(array $suite, array $case, string $path): ConsoleAdapter
    {
        return new ConsoleAdapter($this->project->directory);
    }
}
