<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Bus;

use Middag\Framework\Bus\Conformance\ConformanceCommand;
use Middag\WordPress\Bus\ActionSchedulerRequirement;
use Middag\WordPress\Exception\WordPressConfigurationException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * WP-010, rule 30.
 *
 * @internal
 */
#[CoversClass(ActionSchedulerRequirement::class)]
final class ActionSchedulerRequirementTest extends TestCase
{
    #[Test]
    public function assertNamesTheNeedAndThePackage(): void
    {
        self::assertFalse(ActionSchedulerRequirement::isLoaded(), 'the unit suite has no Action Scheduler');

        try {
            ActionSchedulerRequirement::assert(ConformanceCommand::class);
            self::fail('A missing Action Scheduler must fail.');
        } catch (WordPressConfigurationException $wordPressConfigurationException) {
            self::assertStringContainsString(ConformanceCommand::class, $wordPressConfigurationException->getMessage());
            self::assertStringContainsString('woocommerce/action-scheduler', $wordPressConfigurationException->getMessage());
        }
    }
}
