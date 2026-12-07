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

use Closure;
use Middag\Framework\Cache\CacheBindings;
use Middag\Framework\Http\Auth\CapabilityReference;
use Middag\Framework\Http\Auth\CapabilityRequirement;
use Middag\Framework\Http\HttpKernelFactory;
use Middag\Framework\Http\Security\AccessGate;
use Middag\Framework\Http\Security\AccessOutcome;
use Middag\Framework\Http\Security\AccessRequirements;
use Middag\Framework\Http\Security\AccessSource;
use Middag\Framework\Kernel\Contract\ComponentNameResolverInterface;
use Middag\Framework\Kernel\Contract\HostEventBridgeInterface;
use Middag\Framework\Kernel\Facade\AbstractFacade;
use Middag\Framework\Kernel\HostContext;
use Middag\Framework\Persistence\Model;
use Middag\WordPress\Admin\AdminRouteRegistrar;
use Middag\WordPress\Bus\WpMessengerHooks;
use Middag\WordPress\Http\Routing\PublicRouteRegistrar;
use Middag\WordPress\Http\Routing\RestRouteRegistrar;
use Middag\WordPress\Http\WpRequestFactory;
use Middag\WordPress\Http\WpSurface;
use Middag\WordPress\Runtime\WpContainerCache;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Security\WpNonceVerifier;
use Middag\WordPress\Tests\Fixture\Acme\Greeter as AcmeGreeter;
use Middag\WordPress\Tests\Fixture\Acme\GreeterFacade as AcmeGreeterFacade;
use Middag\WordPress\Tests\Fixture\Other\Greeter as OtherGreeter;
use Middag\WordPress\Tests\Fixture\Other\GreeterFacade as OtherGreeterFacade;
use Middag\WordPress\Tests\Http\ConfigurableRestRequest;
use Middag\WordPress\Tests\Runtime\Fixture\AccessKitKernel;
use Middag\WordPress\Tests\Runtime\Fixture\AcmeKernel;
use Middag\WordPress\Tests\Runtime\Fixture\AcmeModel;
use Middag\WordPress\Tests\Runtime\Fixture\FaultyKernel;
use Middag\WordPress\Tests\Runtime\Fixture\FrontKernel;
use Middag\WordPress\Tests\Runtime\Fixture\OtherKernel;
use Middag\WordPress\Tests\Runtime\Fixture\OtherModel;
use Middag\WordPress\Translation\WpTranslator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use ReflectionFunction;
use ReflectionProperty;
use RuntimeException;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * WP-011, "Two plugins in one process": two plugin kernels booted in one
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

        require_once __DIR__ . '/../stubs/wp-request-stubs.php';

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
        self::assertSame('acme', AcmeKernel::get(AcmeKernel::MARKER)->plugin);
        self::assertSame('other', OtherKernel::get(AcmeKernel::MARKER)->plugin);
        self::assertSame('acme', AcmeKernel::get(WpKernel::class)->component()->componentName());
        self::assertSame('other', OtherKernel::get(WpKernel::class)->component()->componentName());
    }

    #[Test]
    public function eachPluginRunsOnlyItsOwnActions(): void
    {
        AcmeKernel::init();
        OtherKernel::init();

        foreach (['acme', 'other'] as $component) {
            $callbacks = $GLOBALS['__wp_test_actions'][WpMessengerHooks::hookFor($component)] ?? [];

            self::assertCount(1, $callbacks, $component . ' attaches one task callback to its own hook');
            $owner = (new ReflectionFunction(Closure::fromCallable($callbacks[0]['callback'])))->getClosureThis();
            self::assertInstanceOf(WpMessengerHooks::class, $owner);
            self::assertSame(WpMessengerHooks::hookFor($component), $owner->hook(), 'the callback on the hook of ' . $component . ' is its own');
        }

        self::assertNotSame(AcmeKernel::get(WpMessengerHooks::class), OtherKernel::get(WpMessengerHooks::class));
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
        // `<component>-<suffix>`; each plugin's registrar, registered by the
        // library, dispatches through its own plugin's kernel.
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
    public function eachPluginResolvesItsOwnSlugAsTheNativeComponent(): void
    {
        AcmeKernel::init();
        OtherKernel::init();

        self::assertSame('acme', AcmeKernel::get(ComponentNameResolverInterface::class)->nativeComponent());
        self::assertSame('other', OtherKernel::get(ComponentNameResolverInterface::class)->nativeComponent());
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
        // Each plugin in its own plugin directory, both dumping into one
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
            self::assertSame('acme', AcmeKernel::get(AcmeKernel::MARKER)->plugin);
            self::assertSame('other', OtherKernel::get(AcmeKernel::MARKER)->plugin);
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

        self::assertSame('acme', AcmeKernel::get(AcmeKernel::MARKER)->plugin);
        self::assertSame('hello', AcmeGreeterFacade::getFacadeRoot()->greet());
        self::assertSame('other', OtherKernel::get(AcmeKernel::MARKER)->plugin);
        self::assertSame('bonjour', OtherGreeterFacade::getFacadeRoot()->greet());

        try {
            FaultyKernel::container();
            self::fail('A broken plugin has no container.');
        } catch (RuntimeException) {
            self::assertSame('acme', AcmeKernel::get(AcmeKernel::MARKER)->plugin);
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

    #[Test]
    public function eachPluginDecidesWithItsOwnMapAndNonce(): void
    {
        $this->bootTheAccessPlugins();
        $kit = new AccessRequirements(true, [new CapabilityRequirement(reference: new CapabilityReference('known.capability'))], AccessSource::Declared, false, 'middag');
        $orders = new AccessRequirements(true, [new CapabilityRequirement(reference: new CapabilityReference('orders.view'))], AccessSource::Declared, false, 'middag');

        try {
            // The user holds the capability of one plugin only: each gate
            // reads its own map, and a key of the other plugin is unknown.
            $GLOBALS['__wp_test_caps'] = [AccessKitKernel::CAPABILITIES['known.capability'] => true];
            self::assertSame(AccessOutcome::Granted, $this->gateOf(AccessKitKernel::class)->decide($kit, $this->page('GET')));
            self::assertSame(AccessOutcome::CapabilityDenied, $this->gateOf(FrontKernel::class)->decide($kit, $this->page('GET')));
            self::assertSame(AccessOutcome::CapabilityDenied, $this->gateOf(FrontKernel::class)->decide($orders, $this->page('GET')));
            self::assertSame(AccessOutcome::CapabilityDenied, $this->gateOf(AccessKitKernel::class)->decide($orders, $this->page('GET')));

            // Each page nonce is its own plugin's: the other refuses it.
            $GLOBALS['__wp_test_caps'][FrontKernel::CAPABILITIES['orders.view']] = true;
            $kitNonce = wp_create_nonce(AccessKitKernel::COMPONENT . ':middag');
            $frontNonce = wp_create_nonce(FrontKernel::COMPONENT . ':middag');
            self::assertNotSame($kitNonce, $frontNonce);
            self::assertSame(AccessOutcome::Granted, $this->gateOf(AccessKitKernel::class)->decide($kit, $this->page('POST', $kitNonce)));
            self::assertSame(AccessOutcome::CsrfRejected, $this->gateOf(FrontKernel::class)->decide($orders, $this->page('POST', $kitNonce)));
            self::assertSame(AccessOutcome::Granted, $this->gateOf(FrontKernel::class)->decide($orders, $this->page('POST', $frontNonce)));
            self::assertSame(AccessOutcome::CsrfRejected, $this->gateOf(AccessKitKernel::class)->decide($kit, $this->page('POST', $frontNonce)));
        } finally {
            $this->forgetTheAccessPlugins();
        }
    }

    #[Test]
    public function aWpRestNonceIsAcceptedByBoth(): void
    {
        $this->bootTheAccessPlugins();
        $GLOBALS['__wp_test_caps'] = [AccessKitKernel::CAPABILITIES['known.capability'] => true, FrontKernel::CAPABILITIES['orders.view'] => true];

        try {
            // wp_rest is the one action WordPress core verifies for a REST
            // cookie caller: every plugin accepts it on REST, never on a page.
            $nonce = wp_create_nonce(WpNonceVerifier::REST_ACTION);

            foreach ([AccessKitKernel::class => 'known.capability', FrontKernel::class => 'orders.view'] as $plugin => $key) {
                $requirements = new AccessRequirements(true, [new CapabilityRequirement(reference: new CapabilityReference($key))], AccessSource::Declared, false, 'middag');
                self::assertSame(AccessOutcome::Granted, $this->gateOf($plugin)->decide($requirements, $this->rest($nonce)), $plugin);
                self::assertSame(AccessOutcome::CsrfRejected, $this->gateOf($plugin)->decide($requirements, $this->page('POST', $nonce)), $plugin);
            }
        } finally {
            $this->forgetTheAccessPlugins();
        }
    }

    #[Test]
    public function eachPluginKeepsItsTextDomainAndCacheGroup(): void
    {
        unset($GLOBALS['__wp_test_transients'], $GLOBALS['__wp_test_transient_deadline'], $GLOBALS['__wp_test_ext_object_cache']);
        AcmeKernel::init();
        OtherKernel::init();

        $domain = new ReflectionProperty(WpTranslator::class, 'textDomain');
        self::assertSame('acme', $domain->getValue(AcmeKernel::get(TranslatorInterface::class)));
        self::assertSame('other', $domain->getValue(OtherKernel::get(TranslatorInterface::class)));

        $acme = AcmeKernel::get(CacheBindings::SERVICE_ID);
        $other = OtherKernel::get(CacheBindings::SERVICE_ID);
        self::assertInstanceOf(CacheItemPoolInterface::class, $acme);
        self::assertInstanceOf(CacheItemPoolInterface::class, $other);
        self::assertNotSame($acme, $other);

        $acme->save($acme->getItem('shared_key')->set('acme value'));
        self::assertFalse($other->getItem('shared_key')->isHit(), "One plugin read the other plugin's cache entry.");
        $other->save($other->getItem('shared_key')->set('other value'));
        self::assertSame('acme value', $acme->getItem('shared_key')->get());

        // Each entry lives under its own group.
        foreach (array_keys($GLOBALS['__wp_test_transients'] ?? []) as $name) {
            self::assertMatchesRegularExpression('/^(acme|other)_/', (string) $name);
        }

        self::assertCount(2, array_unique(array_map(static fn (string $name): string => explode('_', $name, 2)[0], array_keys($GLOBALS['__wp_test_transients']))));
        unset($GLOBALS['__wp_test_transients'], $GLOBALS['__wp_test_transient_deadline']);
    }

    private function bootTheAccessPlugins(): void
    {
        $GLOBALS['__wp_test_did_action'] = ['init' => 1];
        $GLOBALS['__wp_test_options'] = ['home' => 'https://example.test', 'siteurl' => 'https://example.test'];
        $GLOBALS['__wp_test_logged_in'] = true;
        $GLOBALS['__wp_test_user_id'] = 7;
        AccessKitKernel::init();
        FrontKernel::init();
    }

    private function forgetTheAccessPlugins(): void
    {
        unset($GLOBALS['__wp_test_did_action'], $GLOBALS['__wp_test_options'], $GLOBALS['__wp_test_logged_in'], $GLOBALS['__wp_test_user_id'], $GLOBALS['__wp_test_caps'], $GLOBALS['__wp_test_serving_rest'], $_SERVER['HTTP_ORIGIN']);
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_POST = [];
    }

    /**
     * @param class-string<WpKernel> $plugin
     */
    private function gateOf(string $plugin): AccessGate
    {
        $gate = $plugin::get(HttpKernelFactory::ACCESS_GATE_ID);
        self::assertInstanceOf(AccessGate::class, $gate);

        return $gate;
    }

    private function page(string $method, ?string $nonce = null): Request
    {
        $_SERVER['REQUEST_METHOD'] = $method;
        $_SERVER['REQUEST_URI'] = '/wp-admin/admin-post.php';
        $_SERVER['HTTP_ORIGIN'] = 'https://example.test';
        $_POST = $nonce === null ? [] : ['_wpnonce' => $nonce];

        return (new WpRequestFactory())->fromGlobals(WpSurface::Admin);
    }

    private function rest(string $nonce): Request
    {
        $GLOBALS['__wp_test_serving_rest'] = true;
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $rest = new ConfigurableRestRequest();
        $rest->set_method('POST');
        $rest->restHeaders = ['x_wp_nonce' => [$nonce], 'origin' => ['https://example.test']];

        return (new WpRequestFactory())->fromRestRequest($rest);
    }
}
