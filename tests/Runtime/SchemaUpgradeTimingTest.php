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

use Middag\WordPress\Database\Schema\WpDbDeltaSchemaBuilderAdapter;
use Middag\WordPress\Database\Schema\WpMigrationRunner;
use Middag\WordPress\Database\Schema\WpSchemaSqlRenderer;
use Middag\WordPress\Database\Schema\WpSchemaUpgrader;
use Middag\WordPress\Database\WpTableNames;
use Middag\WordPress\Exception\KernelBootException;
use Middag\WordPress\Persistence\VersionTracker;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Tests\Database\Schema\FakeSchemaWpdb;
use Middag\WordPress\Tests\Runtime\Fixture\LifecycleKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * WP-012 rule 45: the schema upgrade runs at activation without the
 * container, in a request where `plugins_loaded` has already fired, and at
 * boot step 3 before the container, which covers a silent activation and a
 * site never visited since the update; it reads no request input.
 *
 * @internal
 */
#[CoversClass(WpKernel::class)]
#[CoversClass(WpSchemaUpgrader::class)]
final class SchemaUpgradeTimingTest extends TestCase
{
    private false|string $originalLog = false;

    private string $log = '';

    protected function setUp(): void
    {
        $log = tempnam(sys_get_temp_dir(), 'wpk');
        self::assertIsString($log);
        $this->log = $log;
        $this->originalLog = ini_set('error_log', $log);

        require_once __DIR__ . '/../stubs/wp-schema-stubs.php';

        require_once __DIR__ . '/../stubs/wp-request-stubs.php';

        $GLOBALS['__wp_test_options'] = [];
        $GLOBALS['__wp_test_dbdelta'] = [];
        $GLOBALS['__wp_test_actions'] = [];
        $GLOBALS['__wp_test_did_action'] = ['plugins_loaded' => 1];
        $GLOBALS['wp_filter'] = [];
        $GLOBALS['wpdb'] = new FakeSchemaWpdb();
        LifecycleKernel::$calls = [];
        LifecycleKernel::$schemaVersion = 0;
        WpKernel::resetAll();
    }

    protected function tearDown(): void
    {
        ini_set('error_log', (string) $this->originalLog);
        @unlink($this->log);
        WpKernel::resetAll();
        unset($GLOBALS['__wp_test_options'], $GLOBALS['__wp_test_option_autoload'], $GLOBALS['__wp_test_dbdelta'], $GLOBALS['__wp_test_actions'], $GLOBALS['__wp_test_did_action'], $GLOBALS['wp_filter'], $GLOBALS['wpdb'], $GLOBALS['__wp_test_recurring_events']);
        $_GET = [];
        $_POST = [];
        $_REQUEST = [];
        $_COOKIE = [];
    }

    #[Test]
    public function activationNeedsNoContainerAndPluginsLoadedCatchesUp(): void
    {
        // Activation after plugins_loaded: the schema reaches the target, the kernel is not booted.
        LifecycleKernel::$schemaVersion = 1;
        LifecycleKernel::activate();
        self::assertSame(1, $GLOBALS['__wp_test_options']['lifecycle_schema_version'] ?? null);
        self::assertNotSame([], $GLOBALS['__wp_test_dbdelta']);

        try {
            LifecycleKernel::container();
            self::fail('Activation booted the kernel.');
        } catch (KernelBootException) {
            $this->addToAssertionCount(1);
        }

        // An update that adds a column, never activated (silent activation, a
        // site of the network not visited): the boot upgrades before the container.
        WpKernel::resetAll();
        $GLOBALS['__wp_test_dbdelta'] = [];
        LifecycleKernel::$schemaVersion = 2;
        LifecycleKernel::init();

        self::assertSame(2, $GLOBALS['__wp_test_options']['lifecycle_schema_version'] ?? null);
        self::assertNotSame([], $GLOBALS['__wp_test_dbdelta'], 'The boot did not run the upgrade.');
        self::assertNotNull(LifecycleKernel::container());

        // Up to date: a later boot runs no dbDelta().
        WpKernel::resetAll();
        $GLOBALS['__wp_test_dbdelta'] = [];
        LifecycleKernel::init();
        self::assertSame([], $GLOBALS['__wp_test_dbdelta']);
    }

    #[Test]
    public function upgradeReadsNoRequestInput(): void
    {
        LifecycleKernel::$schemaVersion = 1;
        LifecycleKernel::activate();
        $clean = $GLOBALS['__wp_test_dbdelta'];

        WpKernel::resetAll();
        $GLOBALS['__wp_test_options'] = [];
        $GLOBALS['__wp_test_dbdelta'] = [];
        $_GET = ['schema_version' => '99', 'tablePrefix' => 'evil_', 'action' => 'upgrade'];
        $_POST = ['schema_version' => '99', 'tablePrefix' => 'evil_', 'action' => 'upgrade'];
        $_REQUEST = ['schema_version' => '99', 'tablePrefix' => 'evil_', 'action' => 'upgrade'];
        $_COOKIE = ['schema_version' => '99', 'tablePrefix' => 'evil_', 'action' => 'upgrade'];
        LifecycleKernel::activate();

        self::assertSame($clean, $GLOBALS['__wp_test_dbdelta'], 'Request input changed the upgrade.');
        self::assertSame(1, $GLOBALS['__wp_test_options']['lifecycle_schema_version'] ?? null);

        foreach ([WpSchemaUpgrader::class, WpMigrationRunner::class, WpDbDeltaSchemaBuilderAdapter::class, WpSchemaSqlRenderer::class, VersionTracker::class, WpTableNames::class] as $class) {
            $source = (string) file_get_contents((string) (new ReflectionClass($class))->getFileName());
            self::assertDoesNotMatchRegularExpression('/\$_(GET|POST|REQUEST|COOKIE|SERVER|FILES)\b|php:\/\/input/', $source, $class . ' reads request input.');
        }
    }
}
