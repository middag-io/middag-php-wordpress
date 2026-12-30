<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Runtime;

use Closure;
use Middag\Framework\Bus\Command\CommandSerializer;
use Middag\Framework\Bus\Console\RunRecurringCommand;
use Middag\Framework\Bus\Contract\RecurringTurnInterface;
use Middag\Framework\Bus\Contract\RecurringTurnStoreInterface;
use Middag\Framework\Bus\Contract\UserContextResolverInterface;
use Middag\Framework\Bus\DeliveryPolicies;
use Middag\Framework\Bus\DependencyInjection\MessengerConsoleCommands;
use Middag\Framework\Bus\DependencyInjection\MessengerDefinitions;
use Middag\Framework\Bus\DependencyInjection\RecurringCommandPass;
use Middag\Framework\Bus\Schedule\QueuedTurns;
use Middag\Framework\Bus\Schedule\RecurringCommandCatalog;
use Middag\Framework\Bus\Worker\WorkerServices;
use Middag\Framework\Cache\CacheBindings;
use Middag\Framework\Database\AfterCommitQueue;
use Middag\Framework\Database\Contract\ConnectionAdapterInterface;
use Middag\Framework\Database\Contract\SqlDialectInterface;
use Middag\Framework\Database\Contract\TransactionManagerInterface;
use Middag\Framework\Database\Contract\VersionTrackerInterface;
use Middag\Framework\Filesystem\Contract\FilesystemInterface;
use Middag\Framework\Http\Contract\AuthenticatorInterface;
use Middag\Framework\Http\Contract\CapabilityCheckerInterface;
use Middag\Framework\Http\Contract\CapabilityDefinitionInterface;
use Middag\Framework\Http\Contract\ExceptionRendererInterface;
use Middag\Framework\Http\Contract\ResponseEmitterInterface;
use Middag\Framework\Http\HttpKernelFactory;
use Middag\Framework\Http\Inertia\InertiaConfiguration;
use Middag\Framework\Http\Security\CsrfTokenVerifierInterface;
use Middag\Framework\Http\Session\HostSessionStorage;
use Middag\Framework\Http\Session\SessionTarget;
use Middag\Framework\Http\ValidationErrorSerializer;
use Middag\Framework\Kernel\Container\ControllerLocatorPass;
use Middag\Framework\Kernel\Container\HostVisibilityPass;
use Middag\Framework\Kernel\Contract\BootFailurePolicyInterface;
use Middag\Framework\Kernel\Contract\BootstrapInterface;
use Middag\Framework\Kernel\Contract\ComponentNameResolverInterface;
use Middag\Framework\Kernel\Contract\ConfigResolverInterface;
use Middag\Framework\Kernel\Contract\HookfileLoaderInterface;
use Middag\Framework\Kernel\Contract\HookManagerInterface;
use Middag\Framework\Kernel\Contract\HostComponentContextInterface;
use Middag\Framework\Kernel\Contract\HostEventBridgeInterface;
use Middag\Framework\Kernel\Contract\MaintenanceGateInterface;
use Middag\Framework\Kernel\Manager\HookManager;
use Middag\Framework\Kernel\Module\ModuleLoader;
use Middag\Framework\Kernel\ShutdownCleanup;
use Middag\Framework\Kernel\Version\LibraryVersionGuard;
use Middag\Framework\Kernel\Version\LibraryVersionNoticeInterface;
use Middag\Framework\Logging\Console\DebugLogCommand;
use Middag\Framework\Logging\Contract\ActorResolverInterface;
use Middag\Framework\Logging\Contract\OriginResolverInterface;
use Middag\Framework\Logging\Contract\SecretRedactorInterface;
use Middag\Framework\Logging\FailSafeLogger;
use Middag\Framework\Logging\LogTrace;
use Middag\Framework\Logging\RedactingLogger;
use Middag\Framework\Logging\Redactor\DefaultSecretRedactor;
use Middag\Framework\Logging\TraceLogger;
use Middag\Framework\Observability\Contract\ProfileCollectorInterface;
use Middag\Framework\Observability\ErrorReports;
use Middag\Framework\Observability\RequestId;
use Middag\Framework\Privacy\PersonalData;
use Middag\Framework\Shared\Contract\InputTimeZoneProviderInterface;
use Middag\Framework\Shared\Util\Environment;
use Middag\Framework\Translation\MissingTexts;
use Middag\Framework\Translation\Resolver\ViolationKeyMap;
use Middag\Framework\Translation\TranslationProbeInterface;
use Middag\WordPress\Admin\AdminPageFallbackInterface;
use Middag\WordPress\Admin\AdminRouteRegistrar;
use Middag\WordPress\Bus\DependencyInjection\WpMessengerPass;
use Middag\WordPress\Bus\MessengerConsole;
use Middag\WordPress\Bus\WpActionSchedulerTransportFactory;
use Middag\WordPress\Bus\WpFailureRoute;
use Middag\WordPress\Bus\WpFailureTransportFactory;
use Middag\WordPress\Bus\WpHostEventBridge;
use Middag\WordPress\Bus\WpMessengerHooks;
use Middag\WordPress\Bus\WpMessengerTask;
use Middag\WordPress\Bus\WpRecurringScheduler;
use Middag\WordPress\Bus\WpRecurringTurn;
use Middag\WordPress\Bus\WpRecurringTurnStore;
use Middag\WordPress\Bus\WpRedelivery;
use Middag\WordPress\Bus\WpUserContext;
use Middag\WordPress\Cache\WpObjectCacheAdapter;
use Middag\WordPress\Config\WpConfigResolver;
use Middag\WordPress\Database\AfterCommit;
use Middag\WordPress\Database\WpdbConnectionAdapter;
use Middag\WordPress\Database\WpdbSqlDialect;
use Middag\WordPress\Database\WpTableNames;
use Middag\WordPress\Database\WpTransactionManager;
use Middag\WordPress\Filesystem\WpPrivateFilesystem;
use Middag\WordPress\Http\Auth\WpAuthenticator;
use Middag\WordPress\Http\Auth\WpBearerTokenCheck;
use Middag\WordPress\Http\CapabilityDefinitionLocator;
use Middag\WordPress\Http\Client\WpHttpClientFactory;
use Middag\WordPress\Http\Contract\RestControllerInterface;
use Middag\WordPress\Http\Contract\RouterInterface;
use Middag\WordPress\Http\Controller\AbstractWpRestController;
use Middag\WordPress\Http\DependencyInjection\WpAccessPass;
use Middag\WordPress\Http\DependencyInjection\WpRouteAccessCommandPass;
use Middag\WordPress\Http\Inertia\InertiaAdapter;
use Middag\WordPress\Http\Inertia\WpInertiaConfiguration;
use Middag\WordPress\Http\Routing\PublicRouteRegistrar;
use Middag\WordPress\Http\Routing\RestRouteAttributeRegistrar;
use Middag\WordPress\Http\Routing\RestRouteRegistrar;
use Middag\WordPress\Http\Routing\WpRouteAccessReport;
use Middag\WordPress\Http\Routing\WpRouter;
use Middag\WordPress\Http\Security\WpXsrfCookieGuard;
use Middag\WordPress\Http\Session\WpFlashRestoreListener;
use Middag\WordPress\Http\Session\WpSessionGarbageCollector;
use Middag\WordPress\Http\Session\WpSessionHooks;
use Middag\WordPress\Http\Session\WpSessionResponseListener;
use Middag\WordPress\Http\Session\WpSessionsPlace;
use Middag\WordPress\Http\Session\WpSessionStorage;
use Middag\WordPress\Http\WpErrorRequestIdListener;
use Middag\WordPress\Http\WpExceptionRenderer;
use Middag\WordPress\Http\WpInputTimeZoneProvider;
use Middag\WordPress\Http\WpRequestFactory;
use Middag\WordPress\Http\WpRequestId;
use Middag\WordPress\Http\WpRequestIdListener;
use Middag\WordPress\Http\WpResponseEmitter;
use Middag\WordPress\Http\WpRestKernel;
use Middag\WordPress\Http\WpRestRequestValueResolver;
use Middag\WordPress\Logging\DependencyInjection\WpLoggerChainPass;
use Middag\WordPress\Logging\WpActorResolver;
use Middag\WordPress\Logging\WpErrorLogLogger;
use Middag\WordPress\Logging\WpOriginResolver;
use Middag\WordPress\Logging\WpSecretRedactor;
use Middag\WordPress\Mail\EmailTemplateBuilder;
use Middag\WordPress\Mail\WpMailTransport;
use Middag\WordPress\Mail\WpSafeDestinationTransport;
use Middag\WordPress\Persistence\VersionTracker;
use Middag\WordPress\Privacy\PersonalDataPlaces;
use Middag\WordPress\Privacy\PrivacyRegistrar;
use Middag\WordPress\Runtime\Loader\WpHookfileLoader;
use Middag\WordPress\Security\WpCallbackGate;
use Middag\WordPress\Security\WpCapabilityChecker;
use Middag\WordPress\Security\WpCapabilityMap;
use Middag\WordPress\Security\WpNonceVerifier;
use Middag\WordPress\Settings\SettingsPageRegistrar;
use Middag\WordPress\Translation\WpTranslator;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Argument\ServiceClosureArgument;
use Symfony\Component\DependencyInjection\Argument\ServiceLocatorArgument;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use wpdb;

/**
 * WordPress platform bootstrap.
 *
 * Binds the WordPress implementations of the framework's host ports. Every
 * binding is private: the framework's `HostVisibilityPass` publishes only the
 * ids tagged `middag.host_entry`, which this class adds to the library ids
 * that WordPress code or the base kernel reads by id. `\wpdb` is a runtime
 * factory ({@see WpGlobals::wpdb()}), so the dump holds the call and never a
 * handle, and {@see WpDumpParametersPass} keeps every site value out of the
 * container parameters.
 *
 * Governed concerns (signal/outbox, async job dispatch, Item EAV) are not
 * wired here: they live in a non-OSS MIDDAG layer, never in the OSS adapter.
 *
 * @api
 */
final readonly class WpBootstrap implements BootstrapInterface
{
    /** The tag of the REST controllers, read by both REST registrars through their locator and by the access compile check. */
    public const string REST_CONTROLLER_TAG = 'middag.rest_controller';

    /** The tag of the capability definitions, read through a locator; a definition outside it is unknown and denied. */
    public const string CAPABILITY_DEFINITION_TAG = 'middag.capability_definition';

    /** The framework's tag of route middleware, read through `middag.route_middleware_locator`. */
    public const string ROUTE_MIDDLEWARE_TAG = 'middag.route_middleware';

    /** The id of the `\wpdb` factory. */
    public const string WPDB_ID = 'wpdb';

    /** The id of the inner logger: the one a plugin replaces (WP-009, rule 5). */
    public const string INNER_LOGGER_ID = 'middag.wordpress.logger.inner';

    /** The WordPress key fragments the redactor adds to the framework's (WP-009, rule 7). */
    public const array REDACTED_FRAGMENTS = ['nonce', 'cookie', 'session', 'wordpress_logged_in', 'wordpress_sec', 'salt', 'logged_in_key', 'user_pass', 'pass1', 'pass2', 'activation_key', 'rp_key', 'postpass'];

    /**
     * The library ids that WordPress code or the base kernel reads by id.
     *
     * @var list<string>
     */
    private const array HOST_ENTRIES = [
        AdminRouteRegistrar::class,
        LoggerInterface::class,
        ConnectionAdapterInterface::class,
        WpBearerTokenCheck::class,
        WpCallbackGate::class,
        PrivacyRegistrar::class,
        SettingsPageRegistrar::class,
        WpHookRegisters::class,
        WpModules::class,
        LibraryVersionGuard::class,
        PublicRouteRegistrar::class,
        RestRouteAttributeRegistrar::class,
        RestRouteRegistrar::class,
        WpRestKernel::class,
        WpRouter::class,
        WpRouteAccessReport::class,
        WpSessionHooks::class,
        WpMessengerHooks::class,
        MessengerConsole::class,
        WpResponseEmitter::class,
    ];

    /**
     * @param HostComponentContextInterface $component the plugin's component context
     * @param WpPluginOptions               $options   the plugin's values; the table
     *                                                 prefix comes from them, already
     *                                                 validated as `[a-z0-9_]+`, never empty
     */
    public function __construct(
        private HostComponentContextInterface $component,
        private WpPluginOptions $options,
    ) {}

    public function configure(ContainerBuilder $builder): void
    {
        // Platform adapters for the framework's host-bridge contracts.
        $builder->register(ConfigResolverInterface::class, WpConfigResolver::class)
            ->setArguments(WpConfigResolver::argumentsOf($this->component->componentName()));
        $builder->register(UserContextResolverInterface::class, WpUserContext::class);
        $builder->register(MaintenanceGateInterface::class, WpMaintenanceGate::class);
        $builder->register(HookfileLoaderInterface::class, WpHookfileLoader::class)
            ->setArguments([new Reference(LoggerInterface::class)]);

        if ($this->options->scheduleTimezone !== null) {
            $builder->setParameter(RecurringCommandPass::TIMEZONE_PARAMETER, $this->options->scheduleTimezone);
        }

        // A date and time that a person types is read in the zone of the site.
        $builder->register(InputTimeZoneProviderInterface::class, WpInputTimeZoneProvider::class);

        // Database seam: $wpdb behind ConnectionAdapterInterface and its dialect.
        // WpTableNames is the one place that maps a logical table to its physical
        // name (site prefix and the plugin prefix); the dialect is the adapter's.
        $builder->register(self::WPDB_ID, wpdb::class)->setFactory([WpGlobals::class, 'wpdb']);
        $builder->register(WpTableNames::class, WpTableNames::class)
            ->setArguments([new Reference(self::WPDB_ID), $this->options->tablePrefix]);
        $builder->register(ConnectionAdapterInterface::class, WpdbConnectionAdapter::class)
            ->setArguments([new Reference(self::WPDB_ID), new Reference(WpTableNames::class)]);
        $builder->register(SqlDialectInterface::class, WpdbSqlDialect::class)
            ->setFactory([new Reference(ConnectionAdapterInterface::class), 'dialect']);
        // With it the cache of the framework stays out of an open transaction.
        $builder->register(AfterCommitQueue::class, AfterCommitQueue::class)
            ->setFactory([AfterCommit::class, 'queue'])
            ->setArguments([new Reference(self::WPDB_ID)]);
        $builder->register(TransactionManagerInterface::class, WpTransactionManager::class)
            ->setArguments([new Reference(ConnectionAdapterInterface::class), new Reference(LoggerInterface::class)]);

        // Infrastructure ends that already exist. Each takes the identity of the
        // plugin from its options, so two plugins never share a prefix, a group,
        // a version option or an uploads directory.
        // WordPress is the host and the plugin is the component: the context is
        // built from the plugin's component name and its plugin file (the
        // directory is the base path); the asset version is the plugin's own.
        $builder->register(HostComponentContextInterface::class, WpComponentContext::class)
            ->setArguments([$this->options->componentName, $this->component->assetVersion(), \dirname($this->options->pluginFile)]);

        // The one debug decision (WP-009, rules 13 and 14): kernel.debug
        // follows WP_DEBUG and governs the log level only (WP_DEBUG is part of
        // the dump key); what a response shows follows the display of errors,
        // read in the request.
        $builder->setParameter('kernel.debug', WpDebug::fromConstants()->enabled);
        $builder->addCompilerPass(new WpDebugDisplayPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION);

        $this->registerLogging($builder);

        // The fatal error guard (WP-009, rule 16): registered by the serving
        // plugin's main request only, once per process.
        $builder->register(ShutdownCleanup::class, ShutdownCleanup::class)
            ->setArguments([new Reference(LoggerInterface::class)]);
        $builder->register(FatalErrorGuard::class, FatalErrorGuard::class)
            ->setArguments([new Reference(LoggerInterface::class), new Reference(ShutdownCleanup::class), new Reference(ProfileCollectorInterface::class, ContainerBuilder::NULL_ON_INVALID_REFERENCE)])
            ->addTag('kernel.event_listener', ['event' => KernelEvents::REQUEST, 'method' => 'onKernelRequest', 'priority' => 4096]);

        // The renderer of WordPress (WP-009, rule 1): its WpDebug is built in
        // the request, so the display of errors is never compiled into the dump.
        $builder->register(ExceptionRendererInterface::class, WpExceptionRenderer::class)
            ->setArguments([
                (new Definition(WpDebug::class))->setFactory([WpDebug::class, 'fromConstants']),
                new Reference(ValidationErrorSerializer::class, ContainerBuilder::NULL_ON_INVALID_REFERENCE),
                new Reference(ViolationKeyMap::class, ContainerBuilder::NULL_ON_INVALID_REFERENCE),
            ]);

        // The native component of the plugin is its slug, read from that context.
        $builder->register(ComponentNameResolverInterface::class, WpComponentNameResolver::class)
            ->setArguments([new Reference(HostComponentContextInterface::class)]);

        // The translator reads only the plugin's text domain; the framework
        // hands it to the Validator and to the violation key map (WP-012 rule 36).
        $builder->register(TranslatorInterface::class, WpTranslator::class)
            ->setArguments([
                new Reference(HostComponentContextInterface::class),
                $this->options->textDomain,
                [],
                new Reference(MissingTexts::class, ContainerBuilder::NULL_ON_INVALID_REFERENCE),
            ]);
        $builder->setAlias(TranslationProbeInterface::class, TranslatorInterface::class);

        // Mail: the framework binds Symfony's Mailer over this transport (WP-012 rule 4).
        $builder->register(TransportInterface::class, WpMailTransport::class)
            ->setArguments([
                new Reference('event_dispatcher', ContainerBuilder::NULL_ON_INVALID_REFERENCE),
                new Reference(LoggerInterface::class),
            ]);
        // Around the transport, whoever bound it: out of production no customer receives.
        $builder->register(WpSafeDestinationTransport::class, WpSafeDestinationTransport::class)
            ->setDecoratedService(TransportInterface::class, null, WpSafeDestinationTransport::PRIORITY)
            ->setArguments([new Reference('.inner'), new Reference(ConfigResolverInterface::class), new Reference(LoggerInterface::class)]);
        $builder->register(EmailTemplateBuilder::class, EmailTemplateBuilder::class)
            ->setArguments([new Reference(HostComponentContextInterface::class)]);

        // What WordPress answers outside the kernel, and its lines of the log, have an id too.
        $builder->register(RequestId::class, RequestId::class)
            ->setFactory([WpRequestId::class, 'service']);
        // Right after the listener of the framework (1024), which gives a new one.
        $builder->register(WpRequestIdListener::class, WpRequestIdListener::class)
            ->setArguments([new Reference(RequestId::class)])
            ->addTag('kernel.event_listener', ['event' => KernelEvents::REQUEST, 'method' => 'keep', 'priority' => 1023]);
        $builder->register(WpErrorRequestIdListener::class, WpErrorRequestIdListener::class)
            ->addTag('kernel.event_listener', ['event' => KernelEvents::RESPONSE, 'method' => '__invoke', 'priority' => WpErrorRequestIdListener::PRIORITY]);

        // HTTP (WP-012 rule 14): the framework's GuardedHttpClient with the
        // WordPress destination guard, built at run time so the dump holds the
        // call and never the proxy or TLS options; the framework derives the
        // PSR-18 client from it.
        $builder->register(HttpClientInterface::class, HttpClientInterface::class)
            ->setFactory([WpHttpClientFactory::class, 'create'])
            ->setArguments([new Reference(RequestId::class)]);

        // Inertia has one writer (WP-011): the framework's InertiaRequestListener
        // writes this configuration on the main request; it is built at run
        // time, so the dump holds the call and no closure. Shared props are
        // SharedPropsProviderInterface services, autoconfigured by the framework.
        $builder->register(InertiaConfiguration::class, InertiaConfiguration::class)
            ->setFactory([WpInertiaConfiguration::class, 'create'])
            ->setArguments([new Reference(HostComponentContextInterface::class)]);
        $builder->register(InertiaAdapter::class, InertiaAdapter::class)
            ->setArguments([
                new Reference(HostComponentContextInterface::class),
                new Reference(HttpKernelFactory::REQUEST_STACK_ID),
                new Reference(HttpKernelFactory::INERTIA_REQUEST_LISTENER_ID),
            ]);

        $builder->register(HostEventBridgeInterface::class, WpHostEventBridge::class)
            ->setArguments([$this->component->componentName() . '/']);
        $builder->register(VersionTrackerInterface::class, VersionTracker::class)
            ->setArguments([$this->options->versionOption()]);
        // The protected store (WP-006 row 8): a private directory with the
        // controls of the container dump, under uploads unless the plugin
        // passes its own directory.
        $builder->register(FilesystemInterface::class, WpPrivateFilesystem::class)
            ->setArguments([WpPrivateDirectory::pluginSlug($this->options->pluginFile), $this->options->privateDirectory, \dirname($this->options->pluginFile)]);
        $builder->register(CacheBindings::SERVICE_ID, WpObjectCacheAdapter::class)
            ->setArguments([$this->options->cacheGroup]);

        // The string-hook registry behind the plugin's hook facade; the
        // framework defaults return the facade once it is bound.
        $builder->register(HookManagerInterface::class, HookManager::class)->setAutowired(true)
            ->setArgument('$debug', '%kernel.debug%');

        // The channel of the version guard; the base kernel runs the guard at
        // boot step 2 with its own instances, the container holds the same pair.
        $builder->register(LibraryVersionNoticeInterface::class, WpLibraryVersionNotice::class)
            ->setArguments([$this->component->componentName(), $this->options->vendorPath()]);
        $builder->register(LibraryVersionGuard::class, LibraryVersionGuard::class)
            ->setArguments([new Reference(LoggerInterface::class), new Reference(LibraryVersionNoticeInterface::class)]);

        $builder->register(CapabilityDefinitionLocator::class, CapabilityDefinitionLocator::class)->setAutowired(true);

        // Access (WP-008, rule 2): the framework's gate decides login and
        // capability over these two ports; binding the authenticator makes the
        // default "login required". The map is the plugin's, dumped as data.
        $map = $this->options->capabilities;
        $builder->register(WpCapabilityMap::class, WpCapabilityMap::class)
            ->setArguments([
                $map->all(),
                array_values($map->all()),
                array_values(array_filter(array_keys($map->all()), $map->isObjectScoped(...))),
            ]);
        // The plugin's bearerTokenCheck is a closure, which a dump cannot
        // hold: the authenticator gets a closure over the holder, a call the
        // dump expresses, and the base kernel binds the plugin's closure at
        // run time (WP-008, rule 7).
        $builder->register(WpBearerTokenCheck::class, WpBearerTokenCheck::class);
        $builder->register(WpAuthenticator::class, WpAuthenticator::class)
            ->setArguments([
                new Reference(LoggerInterface::class),
                (new Definition(Closure::class))
                    ->setFactory([Closure::class, 'fromCallable'])
                    ->setArguments([new Reference(WpBearerTokenCheck::class)]),
                new Reference(HttpKernelFactory::REQUEST_STACK_ID),
            ]);
        $builder->setAlias(AuthenticatorInterface::class, WpAuthenticator::class);
        $builder->register(CsrfTokenVerifierInterface::class, WpNonceVerifier::class)
            ->setArguments([new Reference(HostComponentContextInterface::class), new Reference(WpAuthenticator::class)]);
        $builder->register(CapabilityCheckerInterface::class, WpCapabilityChecker::class)
            ->setArguments([
                new Reference(WpCapabilityMap::class),
                new Reference(LoggerInterface::class),
                new Reference(CapabilityDefinitionLocator::class),
            ]);

        // One route collection (WP-007, WP-008): the router's. The framework
        // registers an empty RouteCollection only when the host binds none, and
        // its RouterListener, CorsListener and route access command read that
        // id; binding it to the router's own collection makes the kernel match,
        // the CORS preflight and the access report read the routes the plugin
        // added to the router, and AdminRouteRegistrar matches the same object.
        $builder->register(WpRouter::class, WpRouter::class);
        $builder->setAlias(RouterInterface::class, WpRouter::class);
        $builder->register(RouteCollection::class, RouteCollection::class)
            ->setFactory([new Reference(WpRouter::class), 'getRoutes']);

        // No XSRF-TOKEN cookie on WordPress (WP-004, rule 14): the guard
        // removes the one the framework writes, after it, on every response.
        $builder->register(WpXsrfCookieGuard::class, WpXsrfCookieGuard::class)
            ->addTag('kernel.event_listener', ['event' => KernelEvents::RESPONSE, 'method' => '__invoke', 'priority' => WpXsrfCookieGuard::PRIORITY]);

        $this->configureSession($builder);
        $this->configureMessenger($builder);

        // One request factory: the requests of fromGlobals() and
        // fromRestRequest() are adopted by the authenticator, the one object
        // that says which request is stateless (WP-008, rule 7); forRoute()
        // adopts none.
        $builder->register(WpRequestFactory::class, WpRequestFactory::class)
            ->setArguments([false, new Reference(WpAuthenticator::class)]);

        // The response emitter of WordPress (WP-007, rules 11 to 13): the
        // framework's ResponseEmitterInterface, the admin, front and REST
        // entries' emitter.
        $builder->register(WpResponseEmitter::class, WpResponseEmitter::class)
            ->setArguments([new Reference(LoggerInterface::class)]);
        $builder->setAlias(ResponseEmitterInterface::class, WpResponseEmitter::class);

        // The admin entry (WP-007, WP-008 rule 23): registered here, never
        // autowired, so its matcher is the kernel's URL matcher, its kernel
        // the reference to `http_kernel` and its gate the kernel's access
        // gate; WpAccessCheck verifies the three after the compile. The plugin binds AdminPageFallbackInterface or not.
        $builder->register(AdminRouteRegistrar::class, AdminRouteRegistrar::class)
            ->setArguments([
                new Reference(HostComponentContextInterface::class),
                new Reference(WpRouter::class),
                new Reference(HttpKernelFactory::URL_MATCHER_ID),
                new Reference(HttpKernelFactory::KERNEL_ID),
                new Reference(HttpKernelFactory::ACCESS_GATE_ID),
                new Reference(HttpKernelFactory::ACCESS_READER_ID),
                new Reference(WpCapabilityMap::class),
                new Reference(ExceptionRendererInterface::class),
                new Reference(LoggerInterface::class),
                new Reference(WpResponseEmitter::class),
                new Reference(AdminPageFallbackInterface::class, ContainerBuilder::NULL_ON_INVALID_REFERENCE),
                new Reference(WpRequestFactory::class),
                new Reference(WpAuthenticator::class),
            ]);

        // The REST entry (WP-007 rule 9, WP-008 rules 16 to 19): the only
        // writer of register_rest_route(), on the kernel's `http_kernel` and
        // access gate, which WpAccessCheck verifies after the compile. Both
        // registrars register through it.
        $builder->register(WpRestKernel::class, WpRestKernel::class)
            ->setArguments([
                new Reference(HttpKernelFactory::KERNEL_ID),
                new Reference(HttpKernelFactory::ACCESS_GATE_ID),
                new Reference(HttpKernelFactory::ACCESS_READER_ID),
                new Reference(WpRequestFactory::class),
                new Reference(LoggerInterface::class),
                new Reference(CapabilityCheckerInterface::class, ContainerBuilder::NULL_ON_INVALID_REFERENCE),
                new Reference(WpAuthenticator::class),
                new Reference(WpResponseEmitter::class),
                null,
                new Reference(HostComponentContextInterface::class),
            ]);
        // An action that types WP_REST_Request gets WordPress's object, read
        // from the converted request by the framework's argument resolver
        // (WP-007, rule 8).
        $builder->register(WpRestRequestValueResolver::class, WpRestRequestValueResolver::class)
            ->addTag(WpRestRequestValueResolver::TAG, ['priority' => WpRestRequestValueResolver::PRIORITY, 'name' => WpRestRequestValueResolver::class]);
        $builder->register(RestRouteRegistrar::class, RestRouteRegistrar::class)->setAutowired(true)
            ->setArgument('$context', new Reference(HostComponentContextInterface::class));
        $builder->register(RestRouteAttributeRegistrar::class, RestRouteAttributeRegistrar::class)->setAutowired(true)
            ->setArgument('$context', new Reference(HostComponentContextInterface::class));

        // The route access report over the three surfaces (WP-008, rule 27);
        // the framework's command reads its merged collection.
        $builder->register(WpRouteAccessReport::class, WpRouteAccessReport::class)
            ->setArguments([
                new Reference(WpRouter::class),
                new Reference(RestRouteRegistrar::class),
                new Reference(RestRouteAttributeRegistrar::class),
                new Reference(WpRestKernel::class),
                new Reference(HttpKernelFactory::ACCESS_READER_ID),
            ]);

        // The gate of the callbacks outside the kernel (WP-008, rule 25): the
        // kernel's own gate, reader and request factory, and the nonce
        // verifier for a GET action link; WpAccessCheck verifies them.
        $builder->register(WpCallbackGate::class, WpCallbackGate::class)
            ->setArguments([
                new Reference(HttpKernelFactory::ACCESS_GATE_ID),
                new Reference(HttpKernelFactory::ACCESS_READER_ID),
                new Reference(WpRequestFactory::class),
                new Reference(CsrfTokenVerifierInterface::class),
                new Reference(LoggerInterface::class),
                new Reference(WpAuthenticator::class),
            ]);

        // The registrars of the user callbacks the library adds for a plugin
        // (WP-008, rule 24): privacy exporters and erasers, Settings screens.
        // Both ask the callback gate; the plugin reads them by id.
        $builder->register(PrivacyRegistrar::class, PrivacyRegistrar::class)
            ->setArguments([
                new Reference(WpCallbackGate::class),
                new Reference(LoggerInterface::class),
                new Definition(PersonalDataPlaces::class, [new Reference(PersonalData::class), new Reference(WpRequestFactory::class), $this->component->componentName()]),
            ]);
        $builder->register(SettingsPageRegistrar::class, SettingsPageRegistrar::class)
            ->setArguments([new Reference(WpCapabilityMap::class), new Reference(WpCallbackGate::class)]);

        // The front entry (WP-008 rules 20 to 22): the plugin adds its routes
        // and calls register() on `init`; WpKernel::handle() dispatches on
        // `template_redirect` through `http_kernel`, whose access listener
        // decides with the gate; WpAccessCheck verifies the kernel after the
        // compile.
        $builder->register(PublicRouteRegistrar::class, PublicRouteRegistrar::class)
            ->setArguments([
                new Reference(HostComponentContextInterface::class),
                new Reference(WpRouter::class),
                new Reference(HttpKernelFactory::KERNEL_ID),
                new Reference(HttpKernelFactory::ACCESS_READER_ID),
                new Reference(ExceptionRendererInterface::class),
                new Reference(LoggerInterface::class),
                new Reference(WpResponseEmitter::class),
                new Reference(WpRequestFactory::class),
                new Reference(WpAuthenticator::class),
            ]);

        // Boot step 6: the modules, in the order the module loader wrote at
        // build step 5 (none until it runs), then every discovered
        // HookRegisterInterface class no discovered module lists in HOOKS.
        $builder->setParameter(ModuleLoader::ENABLED_PARAMETER, []);
        $builder->setParameter(WpModules::DISCOVERED_PARAMETER, []);
        $builder->register(WpModules::class, WpModules::class)
            ->setArguments(['%' . ModuleLoader::ENABLED_PARAMETER . '%', '%' . WpModules::DISCOVERED_PARAMETER . '%']);
        $builder->register(BootFailurePolicyInterface::class, BootFailurePolicyInterface::class)
            ->setFactory([new Reference(WpModules::class), 'failurePolicy'])
            ->setArguments([new Reference(LoggerInterface::class), new Reference(HostComponentContextInterface::class)]);
        $builder->register(WpHookRegisters::class, WpHookRegisters::class)->setAutowired(true);

        // Lookups by id go through locators built from these tags.
        // A REST controller is a controller of the kernel too: the framework's
        // controller locator and access check read it.
        $builder->registerForAutoconfiguration(RestControllerInterface::class)
            ->addTag(self::REST_CONTROLLER_TAG)
            ->addTag(ControllerLocatorPass::TAG);
        // The container role of the REST base (FW-014, WP-001 rule 5): the
        // controller gets the plugin's container when it is built, as the
        // framework's AbstractController gets its own through the resolver.
        $builder->registerForAutoconfiguration(AbstractWpRestController::class)
            ->addMethodCall('setContainer', [new Reference('service_container')]);
        $builder->registerForAutoconfiguration(CapabilityDefinitionInterface::class)->addTag(self::CAPABILITY_DEFINITION_TAG);

        foreach (self::HOST_ENTRIES as $id) {
            $builder->getDefinition($id)->addTag(HostVisibilityPass::HOST_ENTRY_TAG);
        }

        // Every REST route that is not public declares a capability (WP-008, rule 4).
        $builder->addCompilerPass(new WpAccessPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION);
        $builder->addCompilerPass(new WpRouteAccessCommandPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION);
        $builder->addCompilerPass(new WpDumpParametersPass(early: true), PassConfig::TYPE_BEFORE_REMOVING, WpDumpParametersPass::PRIORITY);
        $builder->addCompilerPass(new WpDumpParametersPass(), PassConfig::TYPE_AFTER_REMOVING, WpDumpParametersPass::PRIORITY);
    }

    public function platform(): string
    {
        return 'wordpress';
    }

    /**
     * The plugin directory.
     */
    public function getProjectRoot(): string
    {
        return $this->component->basePath() ?? \dirname($this->options->pluginFile);
    }

    /**
     * The plugin's values and the debug flag, read at call time: the flag is
     * never compiled into a container definition.
     *
     * @return array{componentName: string, tablePrefix: string, cacheGroup: string, textDomain: string, failureTable: ?string, debug: bool}
     */
    public function getOptions(): array
    {
        return [
            'componentName' => $this->options->componentName,
            'tablePrefix' => $this->options->tablePrefix,
            'cacheGroup' => $this->options->cacheGroup,
            'textDomain' => $this->options->textDomain,
            'failureTable' => $this->options->failureTable,
            'debug' => WpDebug::fromConstants()->enabled,
        ];
    }

    /**
     * The logger chain, the redactor and the actor and origin resolvers of
     * WP-009 (rules 5 to 10). The inner logger is the one id a plugin
     * replaces; {@see WpLoggerChainPass} keeps the two decorators.
     */
    private function registerLogging(ContainerBuilder $builder): void
    {
        $component = new Reference(HostComponentContextInterface::class);
        $builder->register(ActorResolverInterface::class, WpActorResolver::class)->setArguments([$component]);
        $builder->register(OriginResolverInterface::class, WpOriginResolver::class)->setArguments([$component]);

        $builder->register(DefaultSecretRedactor::class, DefaultSecretRedactor::class)
            ->setArguments([self::REDACTED_FRAGMENTS]);
        $builder->register(WpSecretRedactor::class, WpSecretRedactor::class)
            ->setArguments([new Reference(DefaultSecretRedactor::class)]);
        $builder->setAlias(SecretRedactorInterface::class, WpSecretRedactor::class);

        $builder->register(self::INNER_LOGGER_ID, WpErrorLogLogger::class)
            ->setArguments([
                $this->options->componentName,
                new Reference(ActorResolverInterface::class),
                new Reference(OriginResolverInterface::class),
                WpDebug::fromConstants()->enabled,
            ]);

        // What each line says of the plugin (FW-010). Both are part of the key
        // of the dump, so a new version or another environment has its own.
        $builder->setParameter(LogTrace::VERSION_PARAMETER, str_replace('%', '%%', $this->component->assetVersion()));
        $builder->setParameter(LogTrace::ENVIRONMENT_PARAMETER, Environment::isStaging() ? 'staging' : Environment::getEnvironment());

        $chain = (new Definition(FailSafeLogger::class))
            ->setArguments([new Definition(RedactingLogger::class, [
                new Definition(TraceLogger::class, [new Reference(self::INNER_LOGGER_ID), new Reference(LogTrace::class)]),
                new Reference(SecretRedactorInterface::class),
            ])]);
        $builder->setDefinition(LoggerInterface::class, $chain);
        $builder->addCompilerPass(new WpLoggerChainPass($chain, self::INNER_LOGGER_ID), PassConfig::TYPE_BEFORE_OPTIMIZATION, 1000);
    }

    /**
     * The messenger of WordPress (WP-010): the two transport factories, the
     * task, the redelivery, the recurring scheduler, the hooks the base kernel
     * registers at boot step 7, the failed messages console and the pass that
     * checks and wires them. The definitions they read (the worker factory,
     * the serializer, the bus, the catalog) are the framework's, resolved at
     * compile.
     */
    private function configureMessenger(ContainerBuilder $builder): void
    {
        $component = $this->options->componentName;
        $logger = new Reference(LoggerInterface::class);

        $builder->register(WpActionSchedulerTransportFactory::class, WpActionSchedulerTransportFactory::class)
            ->setArguments([$component])
            ->setAutoconfigured(true);
        $builder->register(WpFailureTransportFactory::class, WpFailureTransportFactory::class)
            ->setArguments([new ServiceClosureArgument(new Reference(self::WPDB_ID)), $logger])
            ->setAutoconfigured(true);

        // The pass replaces the empty locator with the failure transport of
        // each host transport, and the null transport list with their names.
        $builder->register(WpFailureRoute::class, WpFailureRoute::class)
            ->setArguments([new ServiceLocatorArgument([]), new Reference(CommandSerializer::class), $logger])
            ->setArgument('$policies', new Reference(DeliveryPolicies::class))
            ->setArgument('$strategies', new Reference(MessengerDefinitions::RETRY_STRATEGY_LOCATOR, ContainerBuilder::NULL_ON_INVALID_REFERENCE))
            ->setArgument('$turns', new Reference(QueuedTurns::class, ContainerBuilder::NULL_ON_INVALID_REFERENCE));
        $builder->register(WpMessengerTask::class, WpMessengerTask::class)
            ->setArguments([new Reference(WorkerServices::FACTORY_ID), new Reference(CommandSerializer::class), $logger, null, new Reference(WpFailureRoute::class)]);
        $builder->register(WpRedelivery::class, WpRedelivery::class)
            ->setArguments([$component, $logger, new ServiceClosureArgument(new Reference(WpFailureRoute::class)), $this->options->maxRedeliveries]);
        $builder->register(WpRecurringScheduler::class, WpRecurringScheduler::class)
            ->setArguments([
                $component,
                [],
                new ServiceClosureArgument(new Reference(RecurringCommandCatalog::class)),
                new ServiceClosureArgument(new Reference('messenger.default_bus')),
                $logger,
                new Reference(RecurringTurnInterface::class),
                new Reference(ErrorReports::class, ContainerBuilder::NULL_ON_INVALID_REFERENCE),
            ]);
        // One turn for the tick and for a run by hand.
        $builder->register(RecurringTurnInterface::class, WpRecurringTurn::class)
            ->setArguments([$component]);
        // With it, a run that goes to a queue keeps the turn until it ends.
        $builder->register(RecurringTurnStoreInterface::class, WpRecurringTurnStore::class)
            ->setArguments([$component]);
        $builder->register(WpMessengerHooks::class, WpMessengerHooks::class)
            ->setArguments([
                $component,
                new ServiceClosureArgument(new Reference(WpMessengerTask::class)),
                new ServiceClosureArgument(new Reference(WpRedelivery::class)),
                $logger,
                new ServiceClosureArgument(new Reference(WpFailureRoute::class)),
                $this->options->maxRedeliveries,
                new ServiceClosureArgument(new Reference(WpRecurringScheduler::class)),
                null,
            ]);

        // The framework's commands, wired at compile as FrameworkBundle wires
        // them; a command the composition lacks drops out of the locator.
        $builder->register(MessengerConsole::class, MessengerConsole::class)
            ->setArguments([new ServiceLocatorArgument([
                MessengerConsole::FAILED_PREFIX . 'show' => new Reference(MessengerConsoleCommands::FAILED_SHOW, ContainerBuilder::IGNORE_ON_INVALID_REFERENCE),
                MessengerConsole::FAILED_PREFIX . 'retry' => new Reference(MessengerConsoleCommands::FAILED_RETRY, ContainerBuilder::IGNORE_ON_INVALID_REFERENCE),
                MessengerConsole::FAILED_PREFIX . 'remove' => new Reference(MessengerConsoleCommands::FAILED_REMOVE, ContainerBuilder::IGNORE_ON_INVALID_REFERENCE),
                RunRecurringCommand::NAME => new Reference(RecurringCommandPass::RUN_COMMAND_ID, ContainerBuilder::IGNORE_ON_INVALID_REFERENCE),
                DebugLogCommand::NAME => new Reference('middag.command.log_debug', ContainerBuilder::IGNORE_ON_INVALID_REFERENCE),
            ]), $logger, new Reference(SecretRedactorInterface::class), null, new Reference('event_dispatcher')]);

        $builder->addCompilerPass(new WpMessengerPass($component, $this->options->failureTable), PassConfig::TYPE_BEFORE_OPTIMIZATION, WpMessengerPass::PRIORITY);
    }

    /**
     * The plugin's session (WP-013): a `HostSession` over its
     * {@see WpSessionStorage}, with bag keys of the plugin, the framework's
     * session listeners (no save listener of the framework: the adapter's
     * {@see WpSessionResponseListener} writes once, on the outermost
     * handling), the flash consumed only by a response that shows it
     * ({@see WpFlashRestoreListener}), the login and logout hooks and the sweep. Binding the host
     * storage gives the CSRF verifier the storage too, so its stateless hook is
     * consulted only when WordPress has no session for the request, and makes
     * the framework share `csrfToken` from the verifier.
     */
    private function configureSession(ContainerBuilder $builder): void
    {
        $component = $this->options->componentName;

        $builder->register(WpSessionStorage::class, WpSessionStorage::class)
            ->setArguments([
                new Reference(HostComponentContextInterface::class),
                new Reference(HttpKernelFactory::REQUEST_STACK_ID),
                new Reference(WpAuthenticator::class),
            ]);
        $builder->setAlias(HostSessionStorage::class, WpSessionStorage::class);

        HttpKernelFactory::registerSession($builder, SessionTarget::Host, [
            'attributes_key' => WpSessionStorage::bagKey($component, 'attributes'),
            'flash_key' => WpSessionStorage::bagKey($component, 'flashes'),
            'flash_bag' => $this->options->flashBag,
            'host_storage' => WpSessionStorage::class,
        ]);

        $builder->register(WpSessionResponseListener::class, WpSessionResponseListener::class)
            ->setArguments([new Reference(WpSessionStorage::class), new Reference(HttpKernelFactory::REQUEST_STACK_ID)])
            ->addTag('kernel.event_listener', ['event' => KernelEvents::RESPONSE, 'method' => 'onKernelResponse', 'priority' => WpSessionResponseListener::PRIORITY]);

        $builder->register(WpFlashRestoreListener::class, WpFlashRestoreListener::class)
            ->addTag('kernel.event_listener', ['event' => KernelEvents::REQUEST, 'method' => 'onKernelRequest', 'priority' => WpFlashRestoreListener::READ_PRIORITY])
            ->addTag('kernel.event_listener', ['event' => KernelEvents::RESPONSE, 'method' => 'onKernelResponse', 'priority' => WpFlashRestoreListener::RESTORE_PRIORITY]);

        $builder->register(WpSessionGarbageCollector::class, WpSessionGarbageCollector::class)
            ->setArguments([new Reference(HostComponentContextInterface::class)]);
        $builder->register(WpSessionsPlace::class, WpSessionsPlace::class)
            ->setArguments([new Reference(HostComponentContextInterface::class)])
            ->addTag(PersonalData::PLACE_TAG);
        $builder->register(WpSessionHooks::class, WpSessionHooks::class)
            ->setArguments([
                new ServiceClosureArgument(new Reference(WpSessionStorage::class)),
                new Reference(WpSessionGarbageCollector::class),
            ]);
    }
}
