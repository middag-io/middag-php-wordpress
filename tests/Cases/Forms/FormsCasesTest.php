<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Cases\Forms;

use Middag\Framework\Tests\Cases\Forms\FormsAdapter;
use Middag\Framework\Tests\Cases\TemporaryProject;
use Middag\WordPress\Tests\Cases\Host\FrameworkCases;
use Middag\WordPress\Tests\Cases\Host\WordPressTestCase;

/** @internal */
final class FormsCasesTest extends WordPressTestCase
{
    private TemporaryProject $project;

    protected function setUp(): void
    {
        parent::setUp();
        $this->project = TemporaryProject::from(FrameworkCases::folder() . '/Forms/App');
    }

    protected function tearDown(): void
    {
        $this->project->remove();
        parent::tearDown();
    }

    protected static function set(): string
    {
        return 'forms';
    }

    protected static function known(): array
    {
        return self::ofTheFramework('c07');
    }

    protected function adapter(array $suite, array $case, string $path): FormsAdapter
    {
        return new FormsAdapter($suite, $this->project);
    }
}
