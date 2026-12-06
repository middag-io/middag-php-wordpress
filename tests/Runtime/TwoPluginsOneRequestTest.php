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

use Middag\Framework\Http\HttpKernelFactory;
use Middag\Framework\Kernel\Contract\HostEventBridgeInterface;
use Middag\Framework\Kernel\Facade\AbstractFacade;
use Middag\Framework\Kernel\HostContext;
use Middag\Framework\Persistence\Model;
use Middag\WordPress\Admin\AdminRouteRegistrar;
use Middag\WordPress\Http\Routing\PublicRouteRegistrar;
use Middag\WordPress\Http\Routing\RestRouteRegistrar;
use Middag\WordPress\Runtime\WpContainerCache;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Tests\Fixture\Acme\Greeter as AcmeGreeter;
use Middag\WordPress\Tests\Fixture\Acme\GreeterFacade as AcmeGreeterFacade;
use Middag\WordPress\Tests\Fixture\Other\Greeter as OtherGreeter;
use Middag\WordPress\Tests\Fixture\Other\GreeterFacade as OtherGreeterFacade;
use Middag\WordPress\Tests\Runtime\Fixture\AcmeKernel;
use Middag\WordPress\Tests\Runtime\Fixture\AcmeModel;
use Middag\WordPress\Tests\Runtime\Fixture\FaultyKernel;
use Middag\WordPress\Tests\Runtime\Fixture\OtherKernel;
use Middag\WordPress\Tests\Runtime\Fixture\OtherModel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * WP-011, "Two plugins in one process": two product kernels booted in one
 * request keep their own instance, container, facade slot, Model slot, swaps,
 * routes, host events and dump class, and a broken one leaves the other
 * working. The rows of the later lots add their methods here.
 *
 * @internal
 */
#[CoversClass(WpKernel::class)]
#[CoversClass(WpContainerCache::class)]
final class TwoPluginsOneRequestTest extends TestCase
{
    private false|string $originalLog = false;

    private string $log = '';

    protected function setUp(): void
    {
        require_once __DIR__ . '/../stubs/wp-schema-stubs.php';

        $GLOBALS['__wp_test_actions'] = [];
        $GLOBALS['__wp_test_dispatched'] = [];
        $GLOBALS['__wp_test_filters'] = [];
        $GLOBALS['__wp_test_shortcodes'] = [];
        $GLOBALS['wp_filter'] = [];
        $GLOBALS['shortcode_tags'] = [];
        FaultyKernel::$failAt = FaultyKernel::WIRE;
        FaultyKernel::$duringWire = null;
        WpKernel::resetAll();
        HostContext::reset();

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
            $GLOBALS['__wp_test_dispatched'],
            $GLOBALS['__wp_test_filters'],
            $GLOBALS['__wp_test_shortcodes'],
            $GLOBALS['wp_filter'],
            $GLOBALS['shortcode_tags'],
        );
    }

    #[Test]
    public function eachPluginResolvesItsOwnContainer(): void
    {
        AcmeKernel::init();
        OtherKernel::init();

        self::assertNotSame(AcmeKernel::container(), OtherKernel::container());
        self::assertSame('acme', AcmeKernel::get(AcmeKernel::MARKER)->product);
        self::assertSame('other', OtherKernel::get(AcmeKernel::MARKER)->product);
        self::assertSame('acme', AcmeKernel::get(WpKernel::class)->component()->componentName());
        self::assertSame('other', OtherKernel::get(WpKernel::class)->component()->componentName());
    }

    #[Test]
    public function facadeSlotsDoNotCrossRead(): void
    {
        AcmeKernel::init();
        OtherKernel::init();

        self::assertSame('hello', AcmeGreeterFacade::getFacadeRoot()->greet());
        self::assertSame('bonjour', OtherGreeterFacade::getFacadeRoot()->greet());
        self::assertSame(AcmeKernel::get(AcmeGreeter::class), AcmeGreeterFacade::getFacadeRoot());
        self::assertSame(OtherKernel::get(OtherGreeter::class), OtherGreeterFacade::getFacadeRoot());
    }

    #[Test]
    public function restNamespacesAreDisjoint(): void
    {
        AcmeKernel::init();
        OtherKernel::init();

        $acme = AcmeKernel::get(RestRouteRegistrar::class);
        $other = OtherKernel::get(RestRouteRegistrar::class);
        self::assertInstanceOf(RestRouteRegistrar::class, $acme);
        self::assertInstanceOf(RestRouteRegistrar::class, $other);

        self::assertSame('acme/v1', $acme->getNamespace());
        self::assertSame('other/v1', $other->getNamespace());
    }

    #[Test]
    public function menuSlugsAndQueryVarsAreDisjoint(): void
    {
        AcmeKernel::init();
        OtherKernel::init();

        // The admin menu slug is the component name and the submenu slug
        // `<component>-<suffix>`; each product's registrar, registered by the
        // library, dispatches through its own product's kernel.
        $acmeAdmin = AcmeKernel::get(AdminRouteRegistrar::class);
        $otherAdmin = OtherKernel::get(AdminRouteRegistrar::class);
        self::assertInstanceOf(AdminRouteRegistrar::class, $acmeAdmin);
        self::assertInstanceOf(AdminRouteRegistrar::class, $otherAdmin);
        self::assertSame('acme', $acmeAdmin->menuSlug());
        self::assertSame('other-settings', $otherAdmin->submenuSlug('settings'));

        $kernelOf = static fn (AdminRouteRegistrar $registrar): mixed => (new ReflectionProperty(AdminRouteRegistrar::class, 'kernel'))->getValue($registrar);
        self::assertSame(AcmeKernel::get(HttpKernelFactory::KERNEL_ID), $kernelOf($acmeAdmin));
        self::assertSame(OtherKernel::get(HttpKernelFactory::KERNEL_ID), $kernelOf($otherAdmin));
        self::assertNotSame(AcmeKernel::get(HttpKernelFactory::KERNEL_ID), OtherKernel::get(HttpKernelFactory::KERNEL_ID));

        $acmeFront = AcmeKernel::get(PublicRouteRegistrar::class);
        $otherFront = OtherKernel::get(PublicRouteRegistrar::class);
        self::assertInstanceOf(PublicRouteRegistrar::class, $acmeFront);
        self::assertInstanceOf(PublicRouteRegistrar::class, $otherFront);
        self::assertSame('acme_route', $acmeFront->queryVar());
        self::assertSame('other_route', $otherFront->queryVar());
    }

    #[Test]
    public function modelSlotsDoNotCrossRead(): void
    {
        AcmeKernel::init();
        OtherKernel::init();

        self::assertNotSame(AcmeModel::getConnectionResolver(), OtherModel::getConnectionResolver());
        self::assertNotSame(AcmeModel::getEventDispatcher(), OtherModel::getEventDispatcher());
        self::assertSame(AcmeKernel::get('event_dispatcher'), AcmeModel::getEventDispatcher());
        self::assertSame(OtherKernel::get('event_dispatcher'), OtherModel::getEventDispatcher());
    }

    #[Test]
    public function aSwapInOneIsInvisibleInTheOther(): void
    {
        AcmeKernel::init();
        OtherKernel::init();

        $fake = new class extends AcmeGreeter {
            public function greet(): string
            {
                return 'swapped';
            }
        };

        AcmeKernel::swap(AcmeGreeter::class, $fake);

        self::assertSame($fake, AcmeGreeterFacade::getFacadeRoot());
        self::assertSame($fake, AcmeKernel::get(AcmeGreeter::class));
        self::assertSame('bonjour', OtherGreeterFacade::getFacadeRoot()->greet());
        self::assertSame('bonjour', OtherKernel::get(OtherGreeter::class)->greet());
    }

    #[Test]
    public function hostEventsOfOnePluginAreNotHeardByTheOther(): void
    {
        AcmeKernel::init();
        OtherKernel::init();

        $acme = AcmeKernel::get(HostEventBridgeInterface::class);
        $other = OtherKernel::get(HostEventBridgeInterface::class);
        $heard = ['acme' => 0, 'other' => 0];

        $acme->listen('quote.created', static function () use (&$heard): void {
            ++$heard['acme'];
        });
        $other->listen('quote.created', static function () use (&$heard): void {
            ++$heard['other'];
        });

        $acme->dispatch('quote.created');

        self::assertSame(['acme' => 1, 'other' => 0], $heard);
        self::assertSame('acme/quote.created', $GLOBALS['__wp_test_dispatched'][0]['hook']);

        $other->dispatch('quote.created');

        self::assertSame(['acme' => 1, 'other' => 1], $heard);
        self::assertSame('other/quote.created', $GLOBALS['__wp_test_dispatched'][1]['hook']);
    }

    #[Test]
    public function theDumpedClassesDoNotCollide(): void
    {
        // Each product in its own plugin directory, both dumping into one
        // directory: the cold boots write two dumps and neither prunes the
        // other's, and both warm boots of the next request include their own.
        $root = DumpTestCase::base() . '/middag-two-' . bin2hex(random_bytes(6));
        $directory = $root . '/container';
        AcmeKernel::$ownPlugin = true;
        OtherKernel::$ownPlugin = true;

        AcmeKernel::$directory = $directory;
        OtherKernel::$directory = $directory;

        try {
            AcmeKernel::init();
            OtherKernel::init();

            self::assertInstanceOf(ContainerBuilder::class, AcmeKernel::container());
            self::assertInstanceOf(ContainerBuilder::class, OtherKernel::container());
            $dumps = glob($directory . '/MiddagWpContainer_*.php') ?: [];
            self::assertCount(2, $dumps);

            WpKernel::resetAll();
            AcmeKernel::init();
            OtherKernel::init();

            $acme = AcmeKernel::container();
            $other = OtherKernel::container();

            self::assertNotInstanceOf(ContainerBuilder::class, $acme);
            self::assertNotInstanceOf(ContainerBuilder::class, $other);
            self::assertNotSame($acme::class, $other::class);
            $loaded = [$acme::class . '.php', $other::class . '.php'];
            $written = array_map(basename(...), $dumps);
            sort($loaded);
            sort($written);
            self::assertSame($written, $loaded);
            self::assertSame('acme', AcmeKernel::get(AcmeKernel::MARKER)->product);
            self::assertSame('other', OtherKernel::get(AcmeKernel::MARKER)->product);
            self::assertSame('hello', AcmeGreeterFacade::getFacadeRoot()->greet());
            self::assertSame('bonjour', OtherGreeterFacade::getFacadeRoot()->greet());
        } finally {
            WpKernel::resetAll();
            AcmeKernel::$ownPlugin = false;
            OtherKernel::$ownPlugin = false;
            AcmeKernel::$directory = null;
            OtherKernel::$directory = null;

            foreach ([...(glob($directory . '/{,.}*', GLOB_BRACE) ?: [])] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }

            @rmdir($directory);
            @rmdir($root);
            DumpTestCase::releaseBase();
        }
    }

    #[Test]
    public function aBrokenPluginLeavesTheOtherWorking(): void
    {
        AcmeKernel::init();
        FaultyKernel::init();
        OtherKernel::init();

        self::assertSame('acme', AcmeKernel::get(AcmeKernel::MARKER)->product);
        self::assertSame('hello', AcmeGreeterFacade::getFacadeRoot()->greet());
        self::assertSame('other', OtherKernel::get(AcmeKernel::MARKER)->product);
        self::assertSame('bonjour', OtherGreeterFacade::getFacadeRoot()->greet());

        try {
            FaultyKernel::container();
            self::fail('A broken product has no container.');
        } catch (RuntimeException) {
            self::assertSame('acme', AcmeKernel::get(AcmeKernel::MARKER)->product);
        }
    }

    #[Test]
    public function defaultSlotsAndHostContextStayUntouched(): void
    {
        AcmeKernel::init();
        OtherKernel::init();

        self::assertNull(HostContext::get());
        self::assertNull(Model::getConnectionResolver());
        self::assertNull(Model::getEventDispatcher());

        $probe = new class extends AbstractFacade {
            public static function getFacadeAccessor(): string
            {
                return AcmeKernel::MARKER;
            }
        };

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Facade container not set');
        $probe::getFacadeRoot();
    }
}
