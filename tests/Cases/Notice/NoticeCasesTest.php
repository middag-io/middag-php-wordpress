<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Cases\Notice;

use Middag\Framework\Tests\Cases\Known;
use Middag\Framework\Tests\Cases\Notice\NoticeAdapter;
use Middag\Framework\Tests\Cases\Outcome;
use Middag\Framework\Tests\Cases\TemporaryProject;
use Middag\WordPress\Tests\Cases\Host\FrameworkCases;
use Middag\WordPress\Tests\Cases\Host\WordPressTestCase;

/** @internal */
final class NoticeCasesTest extends WordPressTestCase
{
    private ?TemporaryProject $project = null;

    protected function tearDown(): void
    {
        $this->project?->remove();
        parent::tearDown();
    }

    protected static function set(): string
    {
        return 'notice';
    }

    protected static function known(): array
    {
        return self::ofTheFramework('r17') + [
            'r18' => new Known(Outcome::Fails, 'WordPress reads the JSON of a call to the REST API before the route, and answers 400 to a broken one, whoever sends it. Nothing runs.', [2 => ['status']]),
            'r19' => new Known(Outcome::Missing, 'The library has no limit of calls in WordPress.', [1 => ['status']]),
        ];
    }

    protected function adapter(array $suite, array $case, string $path): NoticeAdapter
    {
        $this->project = TemporaryProject::from(FrameworkCases::folder() . '/Notice/App');

        return new NoticeAdapter($suite, $this->project->directory);
    }
}
