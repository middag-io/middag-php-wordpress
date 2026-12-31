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

use Middag\Framework\Bus\Contract\UserContextResolverInterface;
use Middag\Framework\Bus\NullUserContextResolver;
use Middag\Framework\Cache\CacheBindings;
use Middag\Framework\Database\Contract\ConnectionAdapterInterface;
use Middag\Framework\Database\Contract\SqlDialectInterface;
use Middag\Framework\Database\Contract\TransactionManagerInterface;
use Middag\Framework\Database\Contract\VersionTrackerInterface;
use Middag\Framework\Filesystem\Contract\FilesystemInterface;
use Middag\Framework\Http\Contract\ExceptionRendererInterface;
use Middag\Framework\Http\Contract\ResponseEmitterInterface;
use Middag\Framework\Http\HttpKernelFactory;
use Middag\Framework\Http\Security\Contract\HostLoginPolicyInterface;
use Middag\Framework\Http\Session\HostSessionStorage;
use Middag\Framework\Kernel\Container\HostVisibilityPass;
use Middag\Framework\Kernel\Contract\BootstrapInterface;
use Middag\Framework\Kernel\Contract\ComponentNameResolverInterface;
use Middag\Framework\Kernel\Contract\ConfigResolverInterface;
use Middag\Framework\Kernel\Contract\HookfileLoaderInterface;
use Middag\Framework\Kernel\Contract\HostComponentContextInterface;
use Middag\Framework\Kernel\Contract\HostEventBridgeInterface;
use Middag\Framework\Kernel\Contract\MaintenanceGateInterface;
use Middag\Framework\Kernel\FrameworkDefaults;
use Middag\Framework\Kernel\Version\LibraryVersionGuard;
use Middag\Framework\Observability\Contract\ErrorReporterInterface;
use Middag\Framework\Observability\Contract\ProfileCollectorInterface;
use Middag\Framework\Observability\NullErrorReporter;
use Middag\Framework\Security\Contract\SignatureVerifierInterface;
use Middag\WordPress\Admin\AdminRouteRegistrar;
use Middag\WordPress\Bus\MessengerConsole;
use Middag\WordPress\Bus\WpHostEventBridge;
use Middag\WordPress\Bus\WpMessengerHooks;
use Middag\WordPress\Bus\WpUserContext;
use Middag\WordPress\Cache\WpObjectCacheAdapter;
use Middag\WordPress\Config\WpConfigResolver;
use Middag\WordPress\Database\WpdbConnectionAdapter;
use Middag\WordPress\Database\WpdbSqlDialect;
use Middag\WordPress\Database\WpTableNames;
use Middag\WordPress\Database\WpTransactionManager;
use Middag\WordPress\Filesystem\WpPrivateFilesystem;
use Middag\WordPress\Http\Auth\WpBearerTokenCheck;
use Middag\WordPress\Http\Routing\PublicRouteRegistrar;
use Middag\WordPress\Http\Routing\RestRouteAttributeRegistrar;
use Middag\WordPress\Http\Routing\RestRouteRegistrar;
use Middag\WordPress\Http\Routing\WpRouteAccessReport;
use Middag\WordPress\Http\Routing\WpRouter;
use Middag\WordPress\Http\Session\WpSessionHooks;
use Middag\WordPress\Http\Session\WpSessionStorage;
use Middag\WordPress\Http\WpResponseEmitter;
use Middag\WordPress\Http\WpRestKernel;
use Middag\WordPress\Persistence\VersionTracker;
use Middag\WordPress\Privacy\PrivacyRegistrar;
use Middag\WordPress\Runtime\Loader\WpHookfileLoader;
use Middag\WordPress\Runtime\WpBootstrap;
use Middag\WordPress\Runtime\WpComponentContext;
use Middag\WordPress\Runtime\WpComponentNameResolver;
use Middag\WordPress\Runtime\WpDebug;
use Middag\WordPress\Runtime\WpGlobals;
use Middag\WordPress\Runtime\WpHookRegisters;
use Middag\WordPress\Runtime\WpMaintenanceGate;
use Middag\WordPress\Runtime\WpModules;
use Middag\WordPress\Runtime\WpPluginOptions;
use Middag\WordPress\Security\WpCallbackGate;
use Middag\WordPress\Settings\SettingsPageRegistrar;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionClass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\PasswordHasher\PasswordHasherInterface;
use wpdb;

/**
 * @internal
 */
final class WpBootstrapTest extends TestCase
{
    private ContainerBuilder $builder;

    protected function setUp(): void
    {
        $this->builder = new ContainerBuilder();
        $this->bootstrap()->configure($this->builder);
    }

    #[Test]
    public function implementsTheFrameworkContract(): void
    {
        self::assertInstanceOf(BootstrapInterface::class, $this->bootstrap());
    }

    #[Test]
    public function registersWpdbAsARuntimeFactory(): void
    {
        $definition = $this->builder->getDefinition(WpBootstrap::WPDB_ID);

        self::assertSame(wpdb::class, $definition->getClass());
        self::assertFalse($definition->isSynthetic());
        self::assertSame([WpGlobals::class, 'wpdb'], $definition->getFactory());
    }

    #[Test]
    public function bindsTheConfigResolverContract(): void
    {
        $definition = $this->builder->getDefinition(ConfigResolverInterface::class);

        self::assertSame(WpConfigResolver::class, $definition->getClass());
        self::assertFalse($definition->isPublic());
    }

    #[Test]
    public function bindsTheUserContextResolverContract(): void
    {
        $definition = $this->builder->getDefinition(UserContextResolverInterface::class);

        self::assertSame(WpUserContext::class, $definition->getClass());
        self::assertFalse($definition->isPublic());
    }

    #[Test]
    public function bindsTheMaintenanceGateContract(): void
    {
        $definition = $this->builder->getDefinition(MaintenanceGateInterface::class);

        self::assertSame(WpMaintenanceGate::class, $definition->getClass());
        self::assertFalse($definition->isPublic());
    }

    #[Test]
    public function bindsTheConnectionAdapterWithTheWpdbReference(): void
    {
        $definition = $this->builder->getDefinition(ConnectionAdapterInterface::class);

        self::assertSame(WpdbConnectionAdapter::class, $definition->getClass());
        self::assertFalse($definition->isPublic());

        $arguments = $definition->getArguments();
        self::assertSame([0, 1, 2, 3], array_keys($arguments), 'by position, for a class that an older copy loaded first');
        self::assertInstanceOf(Reference::class, $arguments[0]);
        self::assertSame(WpBootstrap::WPDB_ID, (string) $arguments[0]);
        self::assertInstanceOf(Reference::class, $arguments[1]);
        self::assertSame(WpTableNames::class, (string) $arguments[1]);
        self::assertNull($arguments[2]);
        self::assertSame('acme', $arguments[3], 'the name that the message of another plugin says');
    }

    #[Test]
    public function theTableNamesTakeThePluginPrefixOfTheBootstrap(): void
    {
        $arguments = $this->builder->getDefinition(WpTableNames::class)->getArguments();

        self::assertSame(WpBootstrap::WPDB_ID, (string) $arguments[0]);
        self::assertSame('acme_', $arguments[1]);
    }

    #[Test]
    public function bindsTheSqlDialectViaTheConnectionAdapterFactory(): void
    {
        $definition = $this->builder->getDefinition(SqlDialectInterface::class);

        self::assertSame(WpdbSqlDialect::class, $definition->getClass());
        self::assertFalse($definition->isPublic());

        $factory = $definition->getFactory();
        self::assertIsArray($factory);
        self::assertInstanceOf(Reference::class, $factory[0]);
        self::assertSame(ConnectionAdapterInterface::class, (string) $factory[0]);
        self::assertSame('dialect', $factory[1]);
    }

    #[Test]
    public function bindsTheHookfileLoaderContract(): void
    {
        $definition = $this->builder->getDefinition(HookfileLoaderInterface::class);

        self::assertSame(WpHookfileLoader::class, $definition->getClass());
        self::assertFalse($definition->isPublic());
    }

    #[Test]
    public function platformIdentifierIsWordpress(): void
    {
        self::assertSame('wordpress', $this->bootstrap()->platform());
    }

    #[Test]
    public function projectRootIsThePluginDirectory(): void
    {
        self::assertSame('/var/www/wp-content/plugins/acme', $this->bootstrap()->getProjectRoot());
    }

    #[Test]
    public function optionsCarryThePluginValuesByName(): void
    {
        self::assertSame(
            [
                'componentName' => 'acme',
                'tablePrefix' => 'acme_',
                'cacheGroup' => 'acme',
                'textDomain' => 'acme',
                'failureTable' => null,
                'debug' => false,
            ],
            $this->bootstrap()->getOptions(),
        );
    }

    #[Test]
    public function implementsBootstrapInterfaceWithNoStaticMember(): void
    {
        $class = new ReflectionClass(WpBootstrap::class);

        self::assertTrue($class->implementsInterface(BootstrapInterface::class));
        self::assertSame([], $class->getStaticProperties());

        foreach ($class->getMethods() as $method) {
            self::assertFalse($method->isStatic(), $method->getName() . '() must not be static.');
        }
    }

    #[Test]
    public function bindsEveryPort(): void
    {
        // The ports whose WordPress end exists at this point. A later area adds
        // its row here when it binds its class.
        $ports = [
            ConfigResolverInterface::class => WpConfigResolver::class,
            UserContextResolverInterface::class => WpUserContext::class,
            MaintenanceGateInterface::class => WpMaintenanceGate::class,
            HookfileLoaderInterface::class => WpHookfileLoader::class,
            HostEventBridgeInterface::class => WpHostEventBridge::class,
            ComponentNameResolverInterface::class => WpComponentNameResolver::class,
            ConnectionAdapterInterface::class => WpdbConnectionAdapter::class,
            SqlDialectInterface::class => WpdbSqlDialect::class,
            VersionTrackerInterface::class => VersionTracker::class,
            FilesystemInterface::class => WpPrivateFilesystem::class,
            TransactionManagerInterface::class => WpTransactionManager::class,
            CacheBindings::SERVICE_ID => WpObjectCacheAdapter::class,
            HostSessionStorage::class => WpSessionStorage::class,
        ];

        foreach ($ports as $id => $class) {
            self::assertTrue($this->builder->has($id), $id . ' is not bound.');
            self::assertSame($class, $this->builder->findDefinition($id)->getClass(), $id);
        }
    }

    #[Test]
    public function thePluginIdentityReachesTheEndsThatHoldOne(): void
    {
        self::assertSame(['acme/'], $this->builder->getDefinition(HostEventBridgeInterface::class)->getArguments());
        self::assertSame(['acme_schema_version'], $this->builder->getDefinition(VersionTrackerInterface::class)->getArguments());
        self::assertSame(['acme', null, '/var/www/wp-content/plugins/acme'], $this->builder->getDefinition(FilesystemInterface::class)->getArguments());
        self::assertSame(['acme'], $this->builder->getDefinition(CacheBindings::SERVICE_ID)->getArguments());
    }

    #[Test]
    public function theLibraryHostEntriesAreTaggedOnce(): void
    {
        $tagged = [];

        foreach ($this->builder->getDefinitions() as $id => $definition) {
            if ($id === 'service_container') {
                continue;
            }

            if ($definition->hasTag(HostVisibilityPass::HOST_ENTRY_TAG)) {
                self::assertCount(1, $definition->getTag(HostVisibilityPass::HOST_ENTRY_TAG), $id . ' carries the tag more than once.');
                $tagged[] = $id;
            }

            self::assertFalse($definition->isPublic(), $id . ' must stay private: the framework pass publishes the tagged ones.');
        }

        sort($tagged);

        self::assertSame([ConnectionAdapterInterface::class, LibraryVersionGuard::class, AdminRouteRegistrar::class, MessengerConsole::class, WpMessengerHooks::class, WpBearerTokenCheck::class, PublicRouteRegistrar::class, RestRouteAttributeRegistrar::class, RestRouteRegistrar::class, WpRouteAccessReport::class, WpRouter::class, WpSessionHooks::class, WpResponseEmitter::class, WpRestKernel::class, PrivacyRegistrar::class, WpHookRegisters::class, WpModules::class, WpCallbackGate::class, SettingsPageRegistrar::class, LoggerInterface::class, HttpKernelFactory::SESSION_ID], $tagged);
    }

    #[Test]
    public function theFrameworkEmitterPortIsTheWordPressEmitter(): void
    {
        HttpKernelFactory::register($this->builder);

        // A private alias on purpose: the entries take the emitter by
        // injection, and the emitter id itself is the host entry.
        self::assertSame(WpResponseEmitter::class, $this->builder->findDefinition(ResponseEmitterInterface::class)->getClass());
        self::assertFalse($this->builder->getAlias(ResponseEmitterInterface::class)->isPublic());
    }

    #[Test]
    public function leavesClassCDefaultsToFrameworkDefaults(): void
    {
        $classC = [
            PasswordHasherInterface::class,
            SignatureVerifierInterface::class,
            ErrorReporterInterface::class,
            ProfileCollectorInterface::class,
        ];

        foreach ($classC as $id) {
            self::assertFalse($this->builder->has($id), $id . ' must be left to the framework default.');
        }

        FrameworkDefaults::register($this->builder);

        self::assertTrue($this->builder->has(PasswordHasherInterface::class), 'The framework default of the hasher stays bound.');
        $hasher = $this->builder->findDefinition(PasswordHasherInterface::class)->getClass();
        self::assertNotNull($hasher);
        self::assertTrue(is_a($hasher, PasswordHasherInterface::class, true));
        $hasher = new $hasher();
        $hash = $hasher->hash('the right one');
        self::assertTrue($hasher->verify($hash, 'the right one'));
        self::assertFalse($hasher->verify($hash, 'another one'));
        // The same letter, typed as one character or as a letter and its accent.
        self::assertTrue($hasher->verify($hasher->hash("se\u{F1}a"), "sen\u{303}a"));
        self::assertSame(NullErrorReporter::class, $this->builder->findDefinition(ErrorReporterInterface::class)->getClass(), 'The framework default of the error reporter stays bound.');
    }

    #[Test]
    public function theWordPressUserContextWinsOverTheFrameworkNullDefault(): void
    {
        FrameworkDefaults::register($this->builder);

        self::assertSame(WpUserContext::class, $this->builder->findDefinition(UserContextResolverInterface::class)->getClass());
        self::assertFalse($this->builder->hasDefinition(NullUserContextResolver::class), 'The null resolver is not registered when the WordPress one is bound.');
    }

    #[Test]
    public function bindsTheHostComponentContextFromTheComponentNameAndThePluginFile(): void
    {
        $definition = $this->builder->getDefinition(HostComponentContextInterface::class);

        self::assertSame(WpComponentContext::class, $definition->getClass());
        self::assertSame(['acme', '1.0.0', '/var/www/wp-content/plugins/acme'], $definition->getArguments());
    }

    #[Test]
    public function bindsNoHostLoginPolicy(): void
    {
        // WP-006 row 47: WordPress core has no site-wide forced login; the
        // framework's default policy stays and a plugin may register its own.
        self::assertFalse($this->builder->has(HostLoginPolicyInterface::class));
    }

    #[Test]
    public function addsNoExceptionsMapping(): void
    {
        // WP-009 rule 11: the level of a failure is Symfony's order; the
        // adapter's exceptions extend MiddagInfrastructureException.
        self::assertFalse($this->builder->hasParameter('middag.exceptions_mapping'));
    }

    #[Test]
    public function debugParametersFollowWpDebug(): void
    {
        // Without WP_DEBUG: debug off for the kernel and the logger.
        self::assertFalse(\defined('WP_DEBUG') && \constant('WP_DEBUG') === true, 'the unit process defines no WP_DEBUG');
        self::assertFalse($this->builder->getParameter('kernel.debug'));
        self::assertFalse($this->builder->getDefinition(WpBootstrap::INNER_LOGGER_ID)->getArgument(3));
        $this->assertTheRendererReadsDebugAtRunTime();
    }

    #[Test]
    #[RunInSeparateProcess]
    public function debugToTheLogLogsAtDebug(): void
    {
        // The usual "debug to the log" site: WP_DEBUG on, display off.
        \define('WP_DEBUG', true);
        \define('WP_DEBUG_DISPLAY', false);
        $builder = new ContainerBuilder();
        $this->bootstrap()->configure($builder);

        self::assertTrue($builder->getParameter('kernel.debug'));
        self::assertTrue($builder->getDefinition(WpBootstrap::INNER_LOGGER_ID)->getArgument(3), 'the logger threshold is debug');
        self::assertTrue($this->bootstrap()->getOptions()['debug']);
        self::assertFalse(WpDebug::fromConstants()->displayEnabled, 'no detail in a response: ErrorBodyDebugTest::debugToTheLogShowsNoDetailInAnyResponse proves it through the kernel');
    }

    #[Test]
    #[RunInSeparateProcess]
    public function debugFollowsWpDebugOnly(): void
    {
        // A development site without WP_DEBUG: the environment type is never a debug switch.
        $GLOBALS['__wp_test_environment_type'] = 'development';
        $builder = new ContainerBuilder();
        $this->bootstrap()->configure($builder);
        self::assertFalse($builder->getParameter('kernel.debug'));

        // WP_DEBUG on a production site turns it on.
        \define('WP_DEBUG', true);
        $GLOBALS['__wp_test_environment_type'] = 'production';
        $builder = new ContainerBuilder();
        $this->bootstrap()->configure($builder);
        self::assertTrue($builder->getParameter('kernel.debug'));
    }

    #[Test]
    public function getOptionsDebugIsWpDebugEnabled(): void
    {
        self::assertSame(WpDebug::fromConstants()->enabled, $this->bootstrap()->getOptions()['debug']);
        self::assertSame($this->builder->getParameter('kernel.debug'), $this->bootstrap()->getOptions()['debug'], 'one decision for the kernel and the options');
    }

    private function assertTheRendererReadsDebugAtRunTime(): void
    {
        $debug = $this->builder->getDefinition(ExceptionRendererInterface::class)->getArgument(0);
        self::assertInstanceOf(Definition::class, $debug);
        self::assertSame([WpDebug::class, 'fromConstants'], $debug->getFactory(), 'the display is read in the request, never compiled');
    }

    private function bootstrap(): WpBootstrap
    {
        $pluginFile = '/var/www/wp-content/plugins/acme/acme.php';

        return new WpBootstrap(
            new WpComponentContext('acme', '1.0.0', \dirname($pluginFile)),
            new WpPluginOptions(pluginFile: $pluginFile, componentName: 'acme', tablePrefix: 'acme_'),
        );
    }
}
