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

use Middag\Framework\Cache\CacheBindings;
use Middag\Framework\Database\Contract\VersionTrackerInterface;
use Middag\Framework\Filesystem\Contract\FilesystemInterface;
use Middag\Framework\Kernel\HostContext;
use Middag\WordPress\Database\WpTableNames;
use Middag\WordPress\Filesystem\WpPrivateFilesystem;
use Middag\WordPress\Mail\WpMailTransport;
use Middag\WordPress\Persistence\VersionTracker;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Tests\Runtime\Fixture\AcmeKernel;
use Middag\WordPress\Tests\Runtime\Fixture\OtherKernel;
use Middag\WordPress\Translation\WpTranslator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use ReflectionProperty;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use wpdb;

/**
 * WP-012 rule 1 and WP-006 rule 6: two products in one request each resolve
 * their own infrastructure ends from their own container, built from their
 * own options, and never read each other's values.
 *
 * @internal
 */
#[CoversClass(WpKernel::class)]
final class TwoProductsInfrastructureTest extends TestCase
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

        $GLOBALS['__wp_test_actions'] = [];
        $GLOBALS['wp_filter'] = [];
        $GLOBALS['wpdb'] = new wpdb();
        WpKernel::resetAll();
        HostContext::reset();
    }

    protected function tearDown(): void
    {
        ini_set('error_log', (string) $this->originalLog);
        @unlink($this->log);
        WpKernel::resetAll();
        unset($GLOBALS['__wp_test_actions'], $GLOBALS['wp_filter'], $GLOBALS['__wp_test_options'], $GLOBALS['__wp_test_option_autoload'], $GLOBALS['__wp_test_transients'], $GLOBALS['__wp_test_transient_deadline'], $GLOBALS['wpdb']);
    }

    #[Test]
    public function eachProductReadsOnlyItsOwnValues(): void
    {
        AcmeKernel::init();
        OtherKernel::init();

        foreach ([TranslatorInterface::class, CacheBindings::SERVICE_ID, WpTableNames::class, VersionTrackerInterface::class, FilesystemInterface::class, TransportInterface::class] as $id) {
            self::assertNotSame(AcmeKernel::get($id), OtherKernel::get($id), $id . ' is shared by the two products.');
        }

        // Text domain.
        $domain = new ReflectionProperty(WpTranslator::class, 'textDomain');
        self::assertSame('acme', $domain->getValue(AcmeKernel::get(TranslatorInterface::class)));
        self::assertSame('other', $domain->getValue(OtherKernel::get(TranslatorInterface::class)));

        // Table names.
        $acmeTables = AcmeKernel::get(WpTableNames::class);
        $otherTables = OtherKernel::get(WpTableNames::class);
        self::assertInstanceOf(WpTableNames::class, $acmeTables);
        self::assertInstanceOf(WpTableNames::class, $otherTables);
        self::assertSame('wp_acme_orders', $acmeTables->physical('orders'));
        self::assertSame('wp_other_orders', $otherTables->physical('orders'));

        // Version option.
        $acmeTracker = AcmeKernel::get(VersionTrackerInterface::class);
        $otherTracker = OtherKernel::get(VersionTrackerInterface::class);
        self::assertInstanceOf(VersionTracker::class, $acmeTracker);
        self::assertInstanceOf(VersionTracker::class, $otherTracker);
        $acmeTracker->setVersion(3);
        self::assertSame(0, $otherTracker->getVersion());
        self::assertSame(['acme_schema_version', 'other_schema_version'], [$acmeTracker->optionName(), $otherTracker->optionName()]);

        // Cache entries.
        $acmeCache = AcmeKernel::get(CacheBindings::SERVICE_ID);
        $otherCache = OtherKernel::get(CacheBindings::SERVICE_ID);
        self::assertInstanceOf(CacheItemPoolInterface::class, $acmeCache);
        self::assertInstanceOf(CacheItemPoolInterface::class, $otherCache);
        $acmeCache->save($acmeCache->getItem('k')->set('acme'));
        self::assertFalse($otherCache->getItem('k')->isHit());

        // Store: each product its own instance, named after its plugin
        // directory (both fixtures share one, so the slug is the same here).
        self::assertInstanceOf(WpPrivateFilesystem::class, AcmeKernel::get(FilesystemInterface::class));
        self::assertInstanceOf(WpPrivateFilesystem::class, OtherKernel::get(FilesystemInterface::class));

        // Mail transport: one per product, no shared listener state.
        self::assertInstanceOf(WpMailTransport::class, AcmeKernel::get(TransportInterface::class));
        self::assertInstanceOf(WpMailTransport::class, OtherKernel::get(TransportInterface::class));
    }
}
