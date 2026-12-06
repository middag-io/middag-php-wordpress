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

use Middag\Framework\Kernel\Container\EventDispatcherRegistrar;
use Middag\Framework\Persistence\Model;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Runtime\WpModelConnectionResolver;
use Middag\WordPress\Tests\Runtime\Fixture\AcmeKernel;
use Middag\WordPress\Tests\Runtime\Fixture\AcmeModel;
use Middag\WordPress\Tests\Runtime\Fixture\OtherKernel;
use Middag\WordPress\Tests\Runtime\Fixture\OtherModel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * WP-011, "Inertia, the Model slot and the session bags": the boot sets the
 * product's own Model slot.
 *
 * @internal
 */
#[CoversClass(WpKernel::class)]
final class ModelSlotBootTest extends TestCase
{
    protected function setUp(): void
    {
        WpKernel::resetAll();
    }

    protected function tearDown(): void
    {
        WpKernel::resetAll();
    }

    #[Test]
    public function theProductModelSlotIsSet(): void
    {
        AcmeKernel::init();

        self::assertInstanceOf(WpModelConnectionResolver::class, AcmeModel::getConnectionResolver());
        self::assertSame(AcmeKernel::get(EventDispatcherRegistrar::SERVICE_ID), AcmeModel::getEventDispatcher());

        // The default slot and another product's slot stay untouched.
        self::assertNotInstanceOf(WpModelConnectionResolver::class, Model::getConnectionResolver());
        self::assertNull(Model::getEventDispatcher());
        self::assertNull(OtherModel::getConnectionResolver());
        self::assertNull(OtherModel::getEventDispatcher());
    }

    #[Test]
    public function twoProductsKeepTheirOwnModelSlot(): void
    {
        AcmeKernel::init();
        OtherKernel::init();

        self::assertSame(AcmeKernel::get(EventDispatcherRegistrar::SERVICE_ID), AcmeModel::getEventDispatcher());
        self::assertSame(OtherKernel::get(EventDispatcherRegistrar::SERVICE_ID), OtherModel::getEventDispatcher());
        self::assertNotSame(AcmeModel::getEventDispatcher(), OtherModel::getEventDispatcher());
        self::assertNotSame(AcmeModel::getConnectionResolver(), OtherModel::getConnectionResolver());
    }

    #[Test]
    public function anOccupiedModelSlotIsReplacedWithAWarning(): void
    {
        $previous = new EventDispatcher();
        AcmeModel::setEventDispatcher($previous);

        $log = tempnam(sys_get_temp_dir(), 'wpk');
        self::assertIsString($log);
        $original = ini_set('error_log', $log);

        try {
            AcmeKernel::init();
        } finally {
            ini_set('error_log', (string) $original);
        }

        $lines = (string) file_get_contents($log);
        unlink($log);

        // The slot is replaced, never refused, and the framework says so.
        self::assertNotSame($previous, AcmeModel::getEventDispatcher());
        self::assertSame(AcmeKernel::get(EventDispatcherRegistrar::SERVICE_ID), AcmeModel::getEventDispatcher());
        self::assertStringContainsString('already held another event dispatcher', $lines);
        self::assertStringContainsString(AcmeModel::class, $lines);
    }
}
