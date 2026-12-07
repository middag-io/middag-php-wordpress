<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Bus;

use Middag\WordPress\Bus\WpFailureTable;
use Middag\WordPress\Diagnostics\CheckResult;
use Middag\WordPress\Diagnostics\Enum\CheckStatus;
use Middag\WordPress\Diagnostics\FailureTableCheck;
use Middag\WordPress\Diagnostics\PackageInspector;
use Middag\WordPress\Diagnostics\PackageProbe;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Tests\Integration\Bus\Fixture\QueueFixtureKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;

/**
 * WP-010, rule 22: the boot report and `doctor` check the failure table of a
 * plugin that has one, with no check declared by the plugin.
 *
 * @internal
 */
#[CoversClass(PackageInspector::class)]
#[CoversClass(WpKernel::class)]
final class FailureTableReportTest extends MessengerIntegrationTestCase
{
    #[Test]
    public function aMissingFailureTableIsReportedEvenWhenTheBootFailedOrNeverRan(): void
    {
        $result = $this->failureTableResult(new PackageProbe('queue-it', '1.0.0', QueueFixtureKernel::class));

        self::assertSame(CheckStatus::Fail, $result->status);
        self::assertStringContainsString($GLOBALS['wpdb']->prefix . QueueFixtureKernel::FAILURE_TABLE, $result->message);
    }

    #[Test]
    public function aFailureTableTheSchemaStepCreatedPasses(): void
    {
        $GLOBALS['wpdb']->query(WpFailureTable::createSql($GLOBALS['wpdb'], QueueFixtureKernel::FAILURE_TABLE));

        self::assertSame(CheckStatus::Pass, $this->failureTableResult(new PackageProbe('queue-it', '1.0.0', QueueFixtureKernel::class))->status);
    }

    #[Test]
    public function aCheckTheProbeDeclaresRunsOnce(): void
    {
        $probe = new PackageProbe('queue-it', '1.0.0', QueueFixtureKernel::class, checks: [new FailureTableCheck($GLOBALS['wpdb'], QueueFixtureKernel::FAILURE_TABLE)]);

        $names = array_map(static fn (CheckResult $result): string => $result->name, (new PackageInspector())->inspect($probe)->results);

        self::assertSame(1, array_count_values($names)[FailureTableCheck::NAME] ?? 0);
    }

    private function failureTableResult(PackageProbe $probe): CheckResult
    {
        foreach ((new PackageInspector())->inspect($probe)->results as $result) {
            if ($result->name === FailureTableCheck::NAME) {
                return $result;
            }
        }

        self::fail('The report has no failure table check.');
    }
}
