<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Cases\Telemetry;

use Middag\Framework\Tests\Cases\Known;
use Middag\Framework\Tests\Cases\Outcome;
use Middag\Framework\Tests\Cases\TemporaryProject;
use Middag\WordPress\Bus\MessengerConsole;
use Middag\WordPress\Tests\Cases\Host\FrameworkCases;
use Middag\WordPress\Tests\Cases\Host\Plugin;
use Middag\WordPress\Tests\Cases\Host\WordPressTestCase;

/** @internal */
final class TelemetryCasesTest extends WordPressTestCase
{
    private TemporaryProject $project;

    private string $log;

    protected function setUp(): void
    {
        parent::setUp();
        $this->log = (string) ini_get('error_log');
        $this->project = TemporaryProject::from(FrameworkCases::folder() . '/Telemetry/App');
    }

    protected function tearDown(): void
    {
        ini_set('error_log', $this->log);
        $this->project->remove();
        parent::tearDown();
    }

    protected static function set(): string
    {
        return 'telemetry';
    }

    protected static function paths(): array
    {
        return [TelemetryAdapter::APPLICATION, TelemetryAdapter::CHANNEL];
    }

    protected static function known(): array
    {
        return self::ofTheFramework('t04') + [
            't05' => new Known(Outcome::Fails, 'The library writes `version_started` once for each version, at the level `info`, and the default logger of a plugin starts at `warning`. So the mark is counted as written, and no line has it. With the detailed log of `app` on, the case passes.', [1 => ['marked'], 4 => ['marked']]),
        ];
    }

    protected static function more(array $options): Plugin
    {
        return new Plugin('', entries: [MessengerConsole::class]);
    }

    protected function adapter(array $suite, array $case, string $path): TelemetryAdapter
    {
        return new TelemetryAdapter($suite, $path, $this->project);
    }
}
