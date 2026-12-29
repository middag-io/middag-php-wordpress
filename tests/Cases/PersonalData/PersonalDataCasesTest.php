<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Cases\PersonalData;

use Middag\Framework\Tests\Cases\PersonalData\PersonalDataAdapter;
use Middag\Framework\Tests\Cases\TemporaryProject;
use Middag\WordPress\Tests\Cases\Host\FrameworkCases;
use Middag\WordPress\Tests\Cases\Host\WordPressTestCase;

/** @internal */
final class PersonalDataCasesTest extends WordPressTestCase
{
    private ?TemporaryProject $project = null;

    protected function tearDown(): void
    {
        $this->project?->remove();
        parent::tearDown();
    }

    protected static function set(): string
    {
        return 'personal-data';
    }

    protected static function known(): array
    {
        return self::ofTheFramework('p07', 'p08', 'p13');
    }

    protected function adapter(array $suite, array $case, string $path): PersonalDataAdapter
    {
        $this->project = TemporaryProject::from(FrameworkCases::folder() . '/PersonalData/App');

        return new PersonalDataAdapter($suite, $this->project->directory);
    }
}
