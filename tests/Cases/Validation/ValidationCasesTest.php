<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Cases\Validation;

use Middag\Framework\Tests\Cases\TemporaryProject;
use Middag\Framework\Tests\Cases\Validation\ValidationAdapter;
use Middag\WordPress\Tests\Cases\Host\FrameworkCases;
use Middag\WordPress\Tests\Cases\Host\WordPressTestCase;

/** @internal */
final class ValidationCasesTest extends WordPressTestCase
{
    private TemporaryProject $project;

    protected function setUp(): void
    {
        parent::setUp();
        $this->project = TemporaryProject::from(FrameworkCases::folder() . '/Validation/App');
    }

    protected function tearDown(): void
    {
        $this->project->remove();
        parent::tearDown();
    }

    protected static function set(): string
    {
        return 'validation';
    }

    protected static function known(): array
    {
        return [];
    }

    protected function adapter(array $suite, array $case, string $path): ValidationAdapter
    {
        return new ValidationAdapter($this->project);
    }
}
