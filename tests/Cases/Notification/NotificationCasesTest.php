<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Cases\Notification;

use Middag\Framework\Tests\Cases\TemporaryProject;
use Middag\WordPress\Tests\Cases\Host\FrameworkCases;
use Middag\WordPress\Tests\Cases\Host\WordPressTestCase;

/** @internal */
final class NotificationCasesTest extends WordPressTestCase
{
    private ?TemporaryProject $project = null;

    protected function tearDown(): void
    {
        $this->project?->remove();
        parent::tearDown();
    }

    protected static function set(): string
    {
        return 'notification';
    }

    protected static function known(): array
    {
        return [];
    }

    protected function adapter(array $suite, array $case, string $path): NotificationAdapter
    {
        $this->project = TemporaryProject::from(FrameworkCases::folder() . '/Notification/App');

        return new NotificationAdapter($suite, $this->project->directory);
    }
}
