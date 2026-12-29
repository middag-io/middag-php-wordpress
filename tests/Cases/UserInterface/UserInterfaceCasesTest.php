<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Cases\UserInterface;

use Middag\Framework\Tests\Cases\TemporaryProject;
use Middag\WordPress\Tests\Cases\Host\FrameworkCases;
use Middag\WordPress\Tests\Cases\Host\WordPressTestCase;

/** @internal */
final class UserInterfaceCasesTest extends WordPressTestCase
{
    private TemporaryProject $project;

    private ?UserInterfaceAdapter $adapter = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->project = TemporaryProject::from(FrameworkCases::folder() . '/UserInterface/App');
    }

    protected function tearDown(): void
    {
        $this->adapter?->stop();
        $this->project->remove();
        parent::tearDown();
    }

    protected static function set(): string
    {
        return 'user-interface';
    }

    protected static function elsewhere(): array
    {
        // Who may show a page of the site inside another is of WordPress and of its server, and a list is the same code with no host.
        return ['i03' => [], 'i06' => []];
    }

    protected static function known(): array
    {
        return [];
    }

    protected function adapter(array $suite, array $case, string $path): UserInterfaceAdapter
    {
        return $this->adapter = new UserInterfaceAdapter($this->project->directory);
    }
}
