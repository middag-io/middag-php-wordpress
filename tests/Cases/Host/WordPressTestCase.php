<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Cases\Host;

use LogicException;
use Middag\Framework\Tests\Cases\Applications;
use Middag\Framework\Tests\Cases\CaseTestCase;
use Middag\Framework\Tests\Cases\Known;
use Middag\Framework\Tests\Cases\RunningApplication;
use Middag\Framework\Tests\Cases\TemporaryProject;

/** A case, with a folder for its plugin and a site where nothing of another case is left. */
abstract class WordPressTestCase extends CaseTestCase
{
    protected string $folder;

    private TemporaryProject $project;

    protected function setUp(): void
    {
        Site::clean();
        Applications::$host = static fn (string $folder, array $options): RunningApplication => new HostedApplication($folder, $options, static::more($options));
        $this->project = TemporaryProject::from(__DIR__ . '/plugin');
        $this->folder = $this->project->directory;
    }

    protected function tearDown(): void
    {
        Site::forget();
        $this->project->remove();
    }

    /**
     * What the plugin of this set has more than its application.
     *
     * @param array<string, mixed> $options
     */
    protected static function more(array $options): Plugin
    {
        return new Plugin('');
    }

    /**
     * What the test of the framework says of these cases of the same set. The answer
     * is of the same code, with a host or with none.
     *
     * @return array<string, Known>
     */
    protected static function ofTheFramework(string ...$ids): array
    {
        /** @var class-string<CaseTestCase> $test */
        $test = str_replace('Middag\WordPress\\', 'Middag\Framework\\', preg_replace('/ByRest(?=CasesTest$)/', '', static::class) ?? '');

        $known = $test::lists()['known'];

        return array_combine($ids, array_map(static fn (string $id): Known => $known[$id] ?? throw new LogicException("{$test} says nothing of {$id}."), $ids));
    }
}
