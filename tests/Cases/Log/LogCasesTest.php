<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Cases\Log;

use Middag\Framework\Tests\Cases\Log\App\src\Line;
use Middag\Framework\Tests\Cases\TemporaryProject;
use Middag\WordPress\Runtime\WpBootstrap;
use Middag\WordPress\Tests\Cases\Host\FrameworkCases;
use Middag\WordPress\Tests\Cases\Host\Plugin;
use Middag\WordPress\Tests\Cases\Host\WordPressTestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/** @internal */
final class LogCasesTest extends WordPressTestCase
{
    private TemporaryProject $project;

    protected function setUp(): void
    {
        parent::setUp();
        $this->project = TemporaryProject::from(FrameworkCases::folder() . '/Log/App');
    }

    protected function tearDown(): void
    {
        $this->project->remove();
        parent::tearDown();
    }

    protected static function set(): string
    {
        return 'log';
    }

    protected static function paths(): array
    {
        return [LogAdapter::APPLICATION, LogAdapter::CHANNEL];
    }

    protected static function known(): array
    {
        return [];
    }

    /** An event of the level `info` is written only where the site says WP_DEBUG. */
    protected static function more(array $options): Plugin
    {
        return new Plugin('', services: static function (ContainerBuilder $builder): void {
            $builder->getDefinition(WpBootstrap::INNER_LOGGER_ID)->setArgument(3, Line::$level === 'info');
        });
    }

    protected function adapter(array $suite, array $case, string $path): LogAdapter
    {
        return new LogAdapter($suite, $path, $this->project);
    }
}
