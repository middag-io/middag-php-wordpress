<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Cases\Modules;

use Middag\Framework\Tests\Cases\Modules\ModulesAdapter;
use Middag\Framework\Tests\Cases\TemporaryProject;
use Middag\WordPress\Tests\Cases\Host\FrameworkCases;
use Middag\WordPress\Tests\Cases\Host\WordPressTestCase;

/** @internal */
final class ModulesCasesTest extends WordPressTestCase
{
    private TemporaryProject $project;

    private string $log;

    protected function setUp(): void
    {
        parent::setUp();
        $this->log = (string) ini_get('error_log');
        $this->project = TemporaryProject::from(FrameworkCases::folder() . '/Modules/App');
    }

    protected function tearDown(): void
    {
        ini_set('error_log', $this->log);
        $this->project->remove();
        parent::tearDown();
    }

    protected static function set(): string
    {
        return 'modules';
    }

    protected static function known(): array
    {
        return [];
    }

    protected function adapter(array $suite, array $case, string $path): object
    {
        $log = $this->project->directory . '/php.log';
        ini_set('error_log', $log);

        return new readonly class(new ModulesAdapter($this->project->directory), $log) {
            public function __construct(private ModulesAdapter $adapter, private string $log) {}

            /**
             * The line of a module that stays off, because of the one that failed,
             * goes to the log of PHP and not to the logger of the plugin.
             *
             * @param array<string, mixed> $step
             *
             * @return array<string, mixed>
             */
            public function start(array $step): array
            {
                $end = $this->adapter->start($step);
                preg_match_all('/Module "([^"]+)" was left off: it needs "([^"]+)"/', (string) @file_get_contents($this->log), $match, PREG_SET_ORDER);

                foreach ($match as [, $module, $missing]) {
                    $end['off'][$module] = "needs {$missing}";
                }

                return $end;
            }
        };
    }
}
