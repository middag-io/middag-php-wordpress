<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Cases\Language;

use Middag\Framework\Tests\Cases\Known;
use Middag\Framework\Tests\Cases\Outcome;
use Middag\Framework\Tests\Cases\TemporaryProject;
use Middag\WordPress\Tests\Cases\Host\CaseKernel;
use Middag\WordPress\Tests\Cases\Host\FrameworkCases;
use Middag\WordPress\Tests\Cases\Host\Plugin;
use Middag\WordPress\Tests\Cases\Host\WordPressTestCase;

/** @internal */
final class LanguageCasesTest extends WordPressTestCase
{
    private TemporaryProject $project;

    protected function setUp(): void
    {
        parent::setUp();
        $this->project = TemporaryProject::from(FrameworkCases::folder() . '/Language/App');
    }

    protected function tearDown(): void
    {
        $this->project->remove();
        parent::tearDown();
    }

    /** The label of a field takes a key and no value, so it runs only the cases with none. */
    public static function cases(): iterable
    {
        yield from parent::cases();

        foreach (['l01', 'l03'] as $id) {
            yield $id . ' ' . LanguageAdapter::LABEL => [$id, LanguageAdapter::LABEL];
        }
    }

    protected static function paths(): array
    {
        return [LanguageAdapter::SERVICE];
    }

    protected static function set(): string
    {
        return 'language';
    }

    protected static function known(): array
    {
        return self::ofTheFramework('l13') + [
            'l03 service' => new Known(Outcome::Fails, 'The key shows, and nobody is told. For a label the log says it once.', [1 => ['told'], 2 => ['told']]),
        ];
    }

    /** The texts of a plugin are in its `languages/`, as its header says. */
    protected static function more(array $options): Plugin
    {
        return new Plugin('', wire: static function (CaseKernel $kernel): void {
            $GLOBALS['wp_textdomain_registry']->set_custom_path('proof', $kernel->component()->basePath() . '/languages');
        });
    }

    protected function adapter(array $suite, array $case, string $path): LanguageAdapter
    {
        return new LanguageAdapter($suite, $path, $this->project);
    }
}
