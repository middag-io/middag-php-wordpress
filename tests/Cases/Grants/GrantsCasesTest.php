<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Cases\Grants;

use Middag\Framework\Tests\Cases\CaseSet;
use Middag\Framework\Tests\Cases\Known;
use Middag\Framework\Tests\Cases\Outcome;
use Middag\Framework\Tests\Cases\TemporaryProject;
use Middag\WordPress\Tests\Cases\Host\FrameworkCases;
use Middag\WordPress\Tests\Cases\Host\WordPressTestCase;
use PHPUnit\Framework\Attributes\Test;

/** @internal */
final class GrantsCasesTest extends WordPressTestCase
{
    private TemporaryProject $project;

    private ?GrantsAdapter $adapter = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->project = TemporaryProject::from(FrameworkCases::folder() . '/Grants/App');
    }

    protected function tearDown(): void
    {
        $this->adapter?->leave();
        $this->project->remove();
        parent::tearDown();
    }

    #[Test]
    public function theAnswerSaysWhy(): void
    {
        $adapter = new GrantsAdapter(CaseSet::named('grants')->suite, $this->project->directory);

        self::assertSame(['status' => 409, 'code' => 'conflict', 'why' => 'It is published, and is not written any more.'], $adapter->open(['thing' => 'd3', 'action' => 'doc.write']));
    }

    protected static function set(): string
    {
        return 'grants';
    }

    protected static function elsewhere(): array
    {
        // WordPress gives a role with no last day.
        return ['g23' => []];
    }

    protected static function known(): array
    {
        return [
            'g17' => new Known(Outcome::NotHere, 'The condition is of the application, in the action and in the list. Nobody runs step 4, where the application would answer to itself.', notRun: [4]),
        ];
    }

    protected function adapter(array $suite, array $case, string $path): GrantsAdapter
    {
        return $this->adapter = new GrantsAdapter($suite, $this->project->directory);
    }
}
