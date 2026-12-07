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

use Middag\WordPress\Bus\ActionSchedulerRequirement;
use Middag\WordPress\Exception\WordPressConfigurationException;
use Middag\WordPress\Tests\Bus\Fixture\Recurring\PruneCommand;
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
    public function assertNamesTheNeedAndBothWaysToGetIt(): void
    {
        self::assertFalse(ActionSchedulerRequirement::isLoaded(), 'the unit suite has no Action Scheduler');

        try {
            ActionSchedulerRequirement::assert(PruneCommand::class);
            self::fail('A missing Action Scheduler must fail.');
        } catch (WordPressConfigurationException $wordPressConfigurationException) {
            self::assertStringContainsString(PruneCommand::class, $wordPressConfigurationException->getMessage());
            self::assertStringContainsString('woocommerce/action-scheduler', $wordPressConfigurationException->getMessage());
            // Both ways a site gets it: the plugin on the site, or the package in the plugin.
            self::assertStringContainsString('install and activate the Action Scheduler plugin', $wordPressConfigurationException->getMessage());
            self::assertStringContainsString('action-scheduler.php from the plugin main file', $wordPressConfigurationException->getMessage());
        }
    }
}
