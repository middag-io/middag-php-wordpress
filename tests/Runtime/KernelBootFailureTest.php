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

use ArrayObject;
use InvalidArgumentException;
use Middag\WordPress\Bus\WpActionSchedulerTransport;
use Middag\WordPress\Bus\WpMessengerHooks;
use Middag\WordPress\Exception\KernelBootException;
use Middag\WordPress\Exception\WordPressConfigurationException;
use Middag\WordPress\Runtime\WpBootFailureNotice;
use Middag\WordPress\Runtime\WpHookSnapshot;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Runtime\WpModelConnectionResolver;
use Middag\WordPress\Support\HookSupport;
use Middag\WordPress\Tests\Bus\Fixture\Recurring\PruneCommand;
use Middag\WordPress\Tests\Runtime\Fixture\AcmeKernel;
use Middag\WordPress\Tests\Runtime\Fixture\CronProductKernel;
use Middag\WordPress\Tests\Runtime\Fixture\FaultyHooks;
use Middag\WordPress\Tests\Runtime\Fixture\FaultyKernel;
use Middag\WordPress\Tests\Runtime\Fixture\FixtureHookFacade;
use Middag\WordPress\Tests\Runtime\Fixture\FixtureModel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use RuntimeException;
use stdClass;
use WP_Hook;

/**
 * WP-011, "Hook snapshot" and "Failure": a failed boot is caught once per
 * process, leaves no hook of its own and no slot, logs one `critical` line and
 * keeps every other product running.
 *
 * @internal
 */
#[CoversClass(WpKernel::class)]
#[CoversClass(WpHookSnapshot::class)]
final class KernelBootFailureTest extends TestCase
{
    private string $log = '';

    private false|string $originalLog = false;

    protected function setUp(): void
    {
        require_once __DIR__ . '/../stubs/wp-schema-stubs.php';

        $GLOBALS['__wp_test_actions'] = [];
        $GLOBALS['__wp_test_filters'] = [];
        $GLOBALS['__wp_test_shortcodes'] = [];
        $GLOBALS['wp_filter'] = [];
        $GLOBALS['shortcode_tags'] = [];
        FaultyKernel::$failAt = FaultyKernel::WIRE;
        FaultyKernel::$duringWire = null;
        FaultyKernel::$boots = 0;
        WpKernel::resetAll();

        $log = tempnam(sys_get_temp_dir(), 'wpk');
        self::assertIsString($log);
        $this->log = $log;
        $this->originalLog = ini_set('error_log', $log);
    }

    protected function tearDown(): void
    {
        ini_set('error_log', (string) $this->originalLog);
        @unlink($this->log);
        WpKernel::resetAll();
        unset(
            $GLOBALS['__wp_test_actions'],
            $GLOBALS['__wp_test_filters'],
            $GLOBALS['__wp_test_shortcodes'],
            $GLOBALS['wp_filter'],
            $GLOBALS['shortcode_tags'],
        );
    }

    #[Test]
    public function eachStepFailureIsCaught(): void
    {
        foreach ([FaultyKernel::OPTIONS, FaultyKernel::BUILD, FaultyKernel::HOOK_CLASSES, FaultyKernel::WIRE] as $step) {
            WpKernel::resetAll();
            FaultyKernel::$failAt = $step;

            FaultyKernel::init();

            try {
                FaultyKernel::container();
                self::fail(sprintf('A failure at "%s" must leave no container.', $step));
            } catch (KernelBootException $kernelBootException) {
                self::assertSame(FaultyKernel::class, $kernelBootException->kernelClass, $step);
                self::assertInstanceOf($step === FaultyKernel::OPTIONS ? InvalidArgumentException::class : RuntimeException::class, $kernelBootException->getPrevious(), $step);
            }
        }
    }

    #[Test]
    public function noHalfBuiltKernelRemains(): void
    {
        FaultyKernel::init();

        self::assertSame([], $this->hooksFrom(FaultyKernel::PLUGIN_FILE));
        $this->expectException(KernelBootException::class);
        FaultyKernel::get(FaultyHooks::class);
    }

    #[Test]
    public function wireHooksAreRemoved(): void
    {
        FaultyKernel::init();

        self::assertFalse($this->hasCallbacks('init'));
        self::assertArrayNotHasKey('faulty_tag', $GLOBALS['shortcode_tags']);
        self::assertSame([], array_values($GLOBALS['__wp_test_actions']['init'] ?? []));
    }

    #[Test]
    public function aFailureAfterTheHookClassesLeavesNoHook(): void
    {
        FaultyKernel::init();

        // The hook class added these at step 6, before wire() failed.
        self::assertFalse($this->hasCallbacks('save_post'));
        self::assertFalse($this->hasCallbacks('the_title'));
        self::assertFalse($this->hasCallbacks('the_content'));
    }

    #[Test]
    public function aDirectAddShortcodeIsRemoved(): void
    {
        FaultyKernel::init();

        self::assertArrayNotHasKey('faulty_direct', $GLOBALS['shortcode_tags']);
    }

    #[Test]
    public function anOverwrittenShortcodeIsRestored(): void
    {
        $theirs = static fn (): string => 'theirs';
        add_shortcode('shared_tag', $theirs);

        FaultyKernel::init();

        self::assertSame($theirs, $GLOBALS['shortcode_tags']['shared_tag']);
    }

    #[Test]
    public function eachCallableShapeResolvesItsFile(): void
    {
        $file = (string) (new ReflectionClass(FaultyHooks::class))->getFileName();
        $here = __FILE__;

        self::assertSame($here, WpHookSnapshot::fileOf(static function (): void {}));
        self::assertSame($file, WpHookSnapshot::fileOf('Middag\WordPress\Tests\Runtime\Fixture\faulty_title'));
        self::assertSame($file, WpHookSnapshot::fileOf([new FaultyHooks(), 'filter']));
        self::assertSame($file, WpHookSnapshot::fileOf([FaultyHooks::class, 'onSave']));
        self::assertSame($file, WpHookSnapshot::fileOf(FaultyHooks::class . '::onSave'));
        self::assertSame($file, WpHookSnapshot::fileOf(new FaultyHooks()));
    }

    #[Test]
    public function anInternalCallableStays(): void
    {
        self::assertNull(WpHookSnapshot::fileOf('strtolower'));
        self::assertNull(WpHookSnapshot::fileOf([new ArrayObject(), 'count']));

        FaultyKernel::$duringWire = static function (): void {
            HookSupport::addFilter('sanitize_title', 'strtolower');
        };

        FaultyKernel::init();

        self::assertTrue($this->hasCallbacks('sanitize_title'));
    }

    #[Test]
    public function aSiblingDirectoryWithTheSamePrefixIsNotMatched(): void
    {
        $root = sys_get_temp_dir() . '/wpk-' . bin2hex(random_bytes(4));
        mkdir($root . '/plugin', 0o777, true);
        mkdir($root . '/plugin-other', 0o777, true);
        file_put_contents($root . '/plugin-other/hooks.php', '<?php');
        file_put_contents($root . '/plugin/hooks.php', '<?php');

        try {
            self::assertFalse(WpHookSnapshot::isUnder($root . '/plugin-other/hooks.php', $root . '/plugin'));
            self::assertTrue(WpHookSnapshot::isUnder($root . '/plugin/hooks.php', $root . '/plugin'));
            self::assertTrue(WpHookSnapshot::isUnder($root . '/plugin/hooks.php', $root . '/plugin/'));
        } finally {
            unlink($root . '/plugin-other/hooks.php');
            unlink($root . '/plugin/hooks.php');
            rmdir($root . '/plugin-other');
            rmdir($root . '/plugin');
            rmdir($root);
        }
    }

    #[Test]
    public function theLibraryDirectoryIsWhereItsClassesLoaded(): void
    {
        $directory = WpHookSnapshot::libraryDirectory();

        self::assertSame(realpath(\dirname(__DIR__, 2) . '/src'), realpath($directory));
        self::assertTrue(WpHookSnapshot::isUnder((string) (new ReflectionClass(HookSupport::class))->getFileName(), $directory));

        // A library callable added during the boot is taken back too.
        FaultyKernel::$duringWire = static function (): void {
            HookSupport::addAction('wp_loaded', [new WpBootFailureNotice('faulty'), 'render']);
        };

        FaultyKernel::init();

        self::assertFalse($this->hasCallbacks('wp_loaded'));
    }

    #[Test]
    public function anotherPluginsHookAddedDuringTheBootIsKept(): void
    {
        // This test file plays another plugin: outside the product and the library.
        $theirs = static function (): void {};
        FaultyKernel::$duringWire = static function () use ($theirs): void {
            add_action('init', $theirs, 3);
        };

        FaultyKernel::init();

        self::assertSame([3], array_keys(array_filter($GLOBALS['wp_filter']['init']->callbacks)));
    }

    #[Test]
    public function theSnapshotIsBySetNotByArrayCopy(): void
    {
        // The hook existed before the boot: an array copy of $wp_filter would
        // share this WP_Hook and see no difference after the boot.
        add_action('init', static function (): void {}, 1);
        $hook = $GLOBALS['wp_filter']['init'];
        self::assertInstanceOf(WP_Hook::class, $hook);

        FaultyKernel::init();

        self::assertSame($hook, $GLOBALS['wp_filter']['init']);
        self::assertSame([1], array_keys(array_filter($hook->callbacks)));
    }

    #[Test]
    public function theSlotsAreUnbound(): void
    {
        FaultyKernel::init();

        self::assertNotInstanceOf(WpModelConnectionResolver::class, FixtureModel::getConnectionResolver());
        self::assertNull(FixtureModel::getEventDispatcher());
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Facade container not set');
        FixtureHookFacade::getFacadeRoot();
    }

    #[Test]
    public function oneCriticalLinePerProcess(): void
    {
        FaultyKernel::init();
        FaultyKernel::init();
        FaultyKernel::handle(...);

        // Only the critical lines: the version guard may add its own warning
        // the first time a product boots in the process.
        $lines = array_values(array_filter(explode("\n", (string) file_get_contents($this->log)), static fn (string $line): bool => str_contains($line, 'critical')));

        self::assertCount(1, $lines);
        self::assertStringContainsString('critical', $lines[0]);
        self::assertStringContainsString(FaultyKernel::class, $lines[0]);
        self::assertStringContainsString(RuntimeException::class, $lines[0]);
        self::assertStringContainsString('wire failed', $lines[0]);
    }

    #[Test]
    public function aFailedBootIsTriedOncePerProcess(): void
    {
        FaultyKernel::init();
        FaultyKernel::init();

        self::assertSame(1, FaultyKernel::$boots);
        self::assertSame('wire failed at /srv/www/secret/path.php', $this->failure()->getPrevious()?->getMessage());
    }

    #[Test]
    public function aBrokenProductDoesNotBreakAnotherProductsPage(): void
    {
        AcmeKernel::init();
        FaultyKernel::init();

        self::assertInstanceOf(stdClass::class, AcmeKernel::get(AcmeKernel::MARKER));
        // Acme's wire() hook on init stays; the broken product's is gone.
        self::assertCount(1, array_merge(...array_values($GLOBALS['wp_filter']['init']->callbacks)));
        self::assertNotNull(WpHookSnapshot::fileOf(array_values(array_merge(...array_values($GLOBALS['wp_filter']['init']->callbacks)))[0]['function']));
    }

    #[Test]
    public function aMissingActionSchedulerLeavesTheLoginWorking(): void
    {
        CronProductKernel::init();

        try {
            CronProductKernel::container();
            self::fail('A cron declaration without Action Scheduler must fail the boot.');
        } catch (KernelBootException $kernelBootException) {
            $cause = $kernelBootException->getPrevious();
            self::assertInstanceOf(WordPressConfigurationException::class, $cause);
            self::assertStringContainsString('woocommerce/action-scheduler', $cause->getMessage());
            self::assertStringContainsString(PruneCommand::class, $cause->getMessage());
        }

        // The assert ran before the session hooks: no hook of the broken
        // product touches the login, so the site's login and logout work.
        foreach (['wp_login', 'set_logged_in_cookie', 'wp_logout'] as $hook) {
            self::assertFalse($this->hasCallbacks($hook), $hook);
        }

        self::assertSame([], $this->hooksFrom(CronProductKernel::PLUGIN_FILE));
    }

    #[Test]
    public function theTaskHookRethrowsOnActionScheduler(): void
    {
        FaultyKernel::$failAt = FaultyKernel::BUILD;
        FaultyKernel::init();

        try {
            do_action(WpMessengerHooks::hookFor('faulty'), ['id' => 'a1', 'origin' => WpActionSchedulerTransport::ORIGIN_ACTION_SCHEDULER, 'transport' => 'async', 'redelivery' => 0]);
            self::fail('The task hook of a product that did not boot must rethrow on Action Scheduler.');
        } catch (KernelBootException $kernelBootException) {
            self::assertSame($this->failure(), $kernelBootException, 'the remembered failure, so Action Scheduler marks the action failed with the boot cause');
        }
    }

    #[Test]
    public function theTaskHookReschedulesOnWpCron(): void
    {
        $GLOBALS['__wp_test_cron'] = [];
        $GLOBALS['__wp_test_scheduled_events'] = [];
        FaultyKernel::$failAt = FaultyKernel::BUILD;
        FaultyKernel::init();
        $hook = WpMessengerHooks::hookFor('faulty');
        $argument = ['id' => 'a1', 'origin' => WpActionSchedulerTransport::ORIGIN_WP_CRON, 'body' => '{}', 'headers' => [], 'transport' => 'async', 'redelivery' => 2];

        do_action($hook, $argument);

        self::assertCount(1, $GLOBALS['__wp_test_scheduled_events'], 'WP-Cron removed the event before it ran: it is scheduled again');
        self::assertSame(['redelivery' => 3] + $argument, $GLOBALS['__wp_test_scheduled_events'][0]['args'][0]);
        self::assertEqualsWithDelta(time() + 300, $GLOBALS['__wp_test_scheduled_events'][0]['timestamp'], 2);

        // With a lease of the same message pending, the lease is the redelivery.
        $GLOBALS['__wp_test_cron'] = [time() + 60 => [$hook => ['k' => ['schedule' => false, 'args' => [['id' => 'b2', 'lease' => 'x'] + $argument]]]]];
        $GLOBALS['__wp_test_scheduled_events'] = [];
        do_action($hook, ['id' => 'b2'] + $argument);
        self::assertSame([], $GLOBALS['__wp_test_scheduled_events']);

        unset($GLOBALS['__wp_test_cron'], $GLOBALS['__wp_test_scheduled_events']);
    }

    #[Test]
    public function uninstallCleansUpWithoutBoot(): void
    {
        $GLOBALS['__wp_test_options'] = ['faulty_rewrite_fingerprint' => 'abc'];
        FaultyKernel::init();

        FaultyKernel::uninstall();

        self::assertArrayNotHasKey('faulty_rewrite_fingerprint', $GLOBALS['__wp_test_options']);
        self::assertSame(1, FaultyKernel::$boots);
        unset($GLOBALS['__wp_test_options']);
    }

    #[Test]
    public function lifecycleRunsWithoutBoot(): void
    {
        $GLOBALS['__wp_test_options'] = ['faulty_rewrite_fingerprint' => 'abc', 'rewrite_rules' => ['x' => 'y']];
        FaultyKernel::init();

        FaultyKernel::deactivate();
        self::assertArrayNotHasKey('rewrite_rules', $GLOBALS['__wp_test_options']);

        $GLOBALS['__wp_test_options']['faulty_rewrite_fingerprint'] = 'abc';
        FaultyKernel::activate();
        self::assertArrayNotHasKey('faulty_rewrite_fingerprint', $GLOBALS['__wp_test_options']);

        self::assertSame(1, FaultyKernel::$boots);
        unset($GLOBALS['__wp_test_options']);
    }

    private function failure(): KernelBootException
    {
        try {
            FaultyKernel::container();
        } catch (KernelBootException $kernelBootException) {
            return $kernelBootException;
        }

        self::fail('The boot was expected to fail.');
    }

    private function hasCallbacks(string $hook): bool
    {
        $wpHook = $GLOBALS['wp_filter'][$hook] ?? null;

        return $wpHook instanceof WP_Hook && array_filter($wpHook->callbacks) !== [];
    }

    /**
     * @return list<string> hook names with a callback defined under the plugin's directory
     */
    private function hooksFrom(string $pluginFile): array
    {
        $found = [];

        foreach ($GLOBALS['wp_filter'] as $hook => $wpHook) {
            foreach ($wpHook->callbacks as $callbacks) {
                foreach ($callbacks as $entry) {
                    $file = WpHookSnapshot::fileOf($entry['function']);

                    if ($file !== null && WpHookSnapshot::isUnder($file, \dirname($pluginFile))) {
                        $found[] = (string) $hook;
                    }
                }
            }
        }

        return $found;
    }
}
