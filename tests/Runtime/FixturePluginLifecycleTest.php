<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Runtime;

use Middag\WordPress\Exception\KernelBootException;
use Middag\WordPress\Http\Session\WpSessionGarbageCollector;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Tests\Database\Schema\FakeSchemaWpdb;
use Middag\WordPress\Tests\Runtime\Fixture\LifecycleKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The lifecycle entries of a fixture product: plain objects only, never a boot.
 *
 * @internal
 */
#[CoversClass(WpKernel::class)]
final class FixturePluginLifecycleTest extends TestCase
{
    protected function setUp(): void
    {
        require_once __DIR__ . '/../stubs/wp-schema-stubs.php';

        $GLOBALS['__wp_test_options'] = ['lifecycle_rewrite_fingerprint' => 'abc', 'rewrite_rules' => ['x' => 'y']];
        $GLOBALS['__wp_test_dbdelta'] = [];
        $GLOBALS['__wp_test_recurring_events'] = [];
        $GLOBALS['__wp_test_cleared_hooks'] = [];
        unset($GLOBALS['__wp_test_next_scheduled']);
        $GLOBALS['wpdb'] = new FakeSchemaWpdb();
        LifecycleKernel::$calls = [];
        LifecycleKernel::$schemaVersion = 0;
        WpKernel::resetAll();
    }

    protected function tearDown(): void
    {
        WpKernel::resetAll();
        unset($GLOBALS['__wp_test_options'], $GLOBALS['__wp_test_option_autoload'], $GLOBALS['__wp_test_dbdelta'], $GLOBALS['wpdb'], $GLOBALS['__wp_test_recurring_events'], $GLOBALS['__wp_test_cleared_hooks'], $GLOBALS['__wp_test_next_scheduled']);
    }

    #[Test]
    public function activationRunsTheProductHookWithoutBooting(): void
    {
        LifecycleKernel::$schemaVersion = 2;

        LifecycleKernel::activate();

        self::assertSame(['activate'], LifecycleKernel::$calls);
        // The schema reached the target first, with no container.
        self::assertSame(2, $GLOBALS['__wp_test_options']['lifecycle_schema_version'] ?? null);
        self::assertNotSame([], $GLOBALS['__wp_test_dbdelta']);
        // The next init flushes the product's rewrite rules.
        self::assertArrayNotHasKey('lifecycle_rewrite_fingerprint', $GLOBALS['__wp_test_options']);
        $this->assertNotBooted();
    }

    #[Test]
    public function uninstallRunsTheProductHook(): void
    {
        LifecycleKernel::uninstall();

        self::assertSame(['uninstall'], LifecycleKernel::$calls);
        self::assertArrayNotHasKey('lifecycle_rewrite_fingerprint', $GLOBALS['__wp_test_options']);
        $this->assertNotBooted();
    }

    #[Test]
    public function deactivationDeletesTheRewriteStateWithoutBooting(): void
    {
        LifecycleKernel::deactivate();

        self::assertSame([], LifecycleKernel::$calls);
        self::assertArrayNotHasKey('lifecycle_rewrite_fingerprint', $GLOBALS['__wp_test_options']);
        self::assertArrayNotHasKey('rewrite_rules', $GLOBALS['__wp_test_options']);
        $this->assertNotBooted();
    }

    #[Test]
    public function activationSchedulesTheSessionSweepOnce(): void
    {
        $hook = WpSessionGarbageCollector::hookFor('lifecycle');

        LifecycleKernel::activate();

        self::assertSame([['recurrence' => 'daily', 'hook' => $hook, 'args' => []]], array_map(
            static fn (array $event): array => ['recurrence' => $event['recurrence'], 'hook' => $event['hook'], 'args' => $event['args']],
            $GLOBALS['__wp_test_recurring_events'] ?? [],
        ));

        // Already scheduled: a second activation adds no second event.
        $GLOBALS['__wp_test_next_scheduled'][$hook] = time() + 60;
        LifecycleKernel::activate();
        self::assertCount(1, $GLOBALS['__wp_test_recurring_events']);
        $this->assertNotBooted();
    }

    #[Test]
    public function deactivationClearsTheSessionSweep(): void
    {
        LifecycleKernel::deactivate();

        self::assertSame([WpSessionGarbageCollector::hookFor('lifecycle')], $GLOBALS['__wp_test_cleared_hooks'] ?? []);
        $this->assertNotBooted();
    }

    private function assertNotBooted(): void
    {
        try {
            LifecycleKernel::container();
            self::fail('A lifecycle entry must not boot the kernel.');
        } catch (KernelBootException $kernelBootException) {
            self::assertNull($kernelBootException->getPrevious());
        }
    }
}
