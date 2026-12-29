<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Cases\Screens;

use Middag\Framework\Tests\Cases\TemporaryProject;
use Middag\WordPress\Tests\Cases\Host\FrameworkCases;
use Middag\WordPress\Tests\Cases\Host\WordPressTestCase;

/** @internal */
final class ScreensCasesTest extends WordPressTestCase
{
    private TemporaryProject $project;

    protected function setUp(): void
    {
        parent::setUp();
        $this->project = TemporaryProject::from(FrameworkCases::folder() . '/Screens/App');
    }

    protected function tearDown(): void
    {
        $this->project->remove();
        parent::tearDown();
    }

    protected static function set(): string
    {
        return 'screens';
    }

    protected static function elsewhere(): array
    {
        // The browser answers them, and what the library refuses in an address is the same code with no host.
        return array_fill_keys(['u03', 'u04', 'u05', 'u06', 'u10', 'u12', 'u13'], []);
    }

    protected static function known(): array
    {
        return [];
    }

    protected function adapter(array $suite, array $case, string $path): ScreensAdapter
    {
        return new ScreensAdapter($this->project);
    }
}
