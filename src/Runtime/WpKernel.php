<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Runtime;

use Closure;
use LogicException;
use Middag\Framework\Bus\DependencyInjection\MessengerConfigurator;
use Middag\Framework\Bus\DependencyInjection\MessengerDefinitions;
use Middag\Framework\Bus\DependencyInjection\MessengerOptions;
use Middag\Framework\Database\Contract\ConnectionAdapterInterface;
use Middag\Framework\Database\Schema\SchemaBuilder;
use Middag\Framework\Http\HttpKernelFactory;
use Middag\Framework\Kernel\Container\EventDispatcherRegistrar;
use Middag\Framework\Kernel\Container\HostVisibilityPass;
use Middag\Framework\Kernel\Container\KernelPasses;
use Middag\Framework\Kernel\Contract\BootFailurePolicyInterface;
use Middag\Framework\Kernel\Contract\HostComponentContextInterface;
use Middag\Framework\Kernel\Contract\HostKernelInterface;
use Middag\Framework\Kernel\Facade\AbstractFacade;
use Middag\Framework\Kernel\Facade\FacadeSwapPass;
use Middag\Framework\Kernel\Facade\FacadeSwapRegistry;
use Middag\Framework\Kernel\Facade\HookFacade;
use Middag\Framework\Kernel\FrameworkDefaults;
use Middag\Framework\Kernel\Module\AbstractModule;
use Middag\Framework\Kernel\Module\ModuleLoader;
use Middag\Framework\Kernel\ServiceDiscovery;
use Middag\Framework\Kernel\Version\LibraryVersionGuard;
use Middag\Framework\Observability\ErrorReports;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Privacy\PersonalData;
use Middag\Framework\Shared\Util\Environment;
use Middag\WordPress\Admin\AdminRouteRegistrar;
use Middag\WordPress\Bus\WpActionSchedulerTransport;
use Middag\WordPress\Bus\WpCronLease;
use Middag\WordPress\Bus\WpMessengerHooks;
use Middag\WordPress\Bus\WpMessengerUninstaller;
use Middag\WordPress\Bus\WpRecurringScheduler;
use Middag\WordPress\Bus\WpRedelivery;
use Middag\WordPress\Cron\CronEventMemory;
use Middag\WordPress\Database\DdlGuard;
use Middag\WordPress\Database\Schema\WpSchemaUpgrader;
use Middag\WordPress\Database\Schema\WpSchemaUpgradeRunningException;
use Middag\WordPress\Database\WpdbConnectionAdapter;
use Middag\WordPress\Database\WpTableNames;
use Middag\WordPress\Diagnostics\Contract\DiagnosticCheckInterface;
use Middag\WordPress\Diagnostics\FailureTableCheck;
use Middag\WordPress\Diagnostics\PermalinkStructureCheck;
use Middag\WordPress\Exception\KernelBootException;
use Middag\WordPress\Exception\WpTransactionOpenException;
use Middag\WordPress\Http\Auth\WpBearerTokenCheck;
use Middag\WordPress\Http\Routing\PublicRouteRegistrar;
use Middag\WordPress\Http\Session\WpSessionGarbageCollector;
use Middag\WordPress\Http\Session\WpSessionHooks;
use Middag\WordPress\Http\WpRequestId;
use Middag\WordPress\Logging\LoggerWithoutContainer;
use Middag\WordPress\Privacy\PrivacyRegistrar;
use Middag\WordPress\Runtime\Contract\PluginUninstallInterface;
use Middag\WordPress\Support\CronSupport;
use Middag\WordPress\Support\GlobalsSupport;
use Middag\WordPress\Support\HookSupport;
use Middag\WordPress\Support\NetworkSupport;
use Middag\WordPress\Support\ShortcodeSupport;
use Middag\WordPress\Support\TransientSupport;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface as SymfonyContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\Exception\ServiceNotFoundException;
use Throwable;
use wpdb;

/**
 * The adapter's base kernel. Each plugin declares one
 * `final class Kernel extends WpKernel` and supplies its values through
 * {@see plugin()}; the base owns the boot, the entries and the lifecycle.
 *
 * One instance per plugin class: the instance map is keyed by `static::class`,
 * so two plugin kernels never read each other's instance or container. A
 * static entry called on `WpKernel` itself throws {@see LogicException}.
 *
 * The adapter's static state is a closed list of properties of this class,
 * all cleared by {@see resetAll()}.
 *
 * The lifecycle, by entry of `HostKernelInterface`, as the framework leaves
 * each choice to the host:
 * - {@see init()} boots once per process and never throws for a plugin
 *   kernel: a boot failure is kept, the plugin stays inert, and no later call
 *   boots again;
 * - {@see container()}, {@see get()} and {@see dispatch()} before a boot, or
 *   after a failed one, throw {@see KernelBootException} (the kept failure
 *   itself after a failed boot);
 * - {@see handle()} runs only on `admin_init` and `template_redirect`, and
 *   throws {@see LogicException} on any other action.
 *
 * @api
 */
abstract class WpKernel implements HostKernelInterface
{
    /** What a plugin file that says no version has. */
    private const string NO_VERSION = '0';

    private const string ADMIN_ENTRY_ACTION = 'admin_init';

    private const string FRONT_ENTRY_ACTION = 'template_redirect';

    /** @var array<class-string<WpKernel>, KernelBootException|WpKernel> an instance or a remembered boot failure per plugin class */
    private static array $kernels = [];

    /**
     * The serving plugin of this request (WP-011, "Serving plugin"): the
     * component whose registered handler WordPress dispatched, recorded when
     * that handler is reached and never changed for the rest of the request.
     */
    private static ?string $serving = null;

    /** Whether the main request of this process was handed out. */
    private static bool $mainHandled = false;

    /** Whether the fatal error guard of this process was registered (WP-009, rule 16). */
    private static bool $shutdownGuard = false;

    /** @var array<string, true> the plugins whose uninstall runs now, by table prefix */
    private static array $uninstalling = [];

    private ?ContainerInterface $container = null;

    private ?WpComponentContext $component = null;

    private bool $slotsBound = false;

    private ?WpPluginOptions $options = null;

    private ?WpHookSnapshot $snapshot = null;

    final protected function __construct() {}

    // ------------------------------------------------------------------
    // Static entries (HostKernelInterface), always on the plugin's class
    // ------------------------------------------------------------------

    /**
     * Boot the plugin once per process. A later call returns; a boot failure
     * is caught and remembered, so the plugin stays inert and no later call
     * boots again. It never throws for a plugin kernel.
     *
     * @throws LogicException when called on WpKernel itself
     */
    final public static function init(): void
    {
        $class = self::pluginClass();

        if (isset(self::$kernels[$class])) {
            return;
        }

        $kernel = new static();

        try {
            // Before the boot's hook snapshot: a failed boot keeps them.
            self::registerNetworkHooks(self::pluginOptions());
            self::repairSiteActivation(self::pluginOptions());
            $kernel->boot();
            self::$kernels[$class] = $kernel;
        } catch (Throwable $throwable) {
            self::$kernels[$class] = $kernel->fail($throwable);
        }
    }

    /**
     * Run the plugin's entry for the current WordPress action: the admin
     * early entry ({@see AdminRouteRegistrar::handleEarlyRequest()}) on
     * `admin_init`, which acts only on `admin.php` with a page slug this
     * plugin registered, and the front entry
     * ({@see PublicRouteRegistrar::dispatch()}) on `template_redirect`
     * (WP-007, WP-011).
     *
     * @throws LogicException      on any other action
     * @throws KernelBootException before a boot or after a failed one
     */
    final public static function handle(): void
    {
        $action = HookSupport::currentAction();

        match ($action) {
            self::ADMIN_ENTRY_ACTION => self::service(AdminRouteRegistrar::class)->handleEarlyRequest(),
            self::FRONT_ENTRY_ACTION => self::service(PublicRouteRegistrar::class)->dispatch(),
            default => throw new LogicException(sprintf(
                '%s::handle() runs on "%s" or "%s", not on "%s".',
                self::pluginClass(),
                self::ADMIN_ENTRY_ACTION,
                self::FRONT_ENTRY_ACTION,
                $action === false ? 'no action' : $action,
            )),
        };
    }

    /**
     * The plugin's container.
     *
     * @throws KernelBootException before a boot or after a failed one
     * @throws LogicException      when called on WpKernel itself
     */
    final public static function container(): ContainerInterface
    {
        $class = self::pluginClass();
        $kernel = self::$kernels[$class] ?? null;

        if ($kernel instanceof KernelBootException) {
            throw $kernel;
        }

        if (!$kernel instanceof self || !$kernel->container instanceof ContainerInterface) {
            throw KernelBootException::notBooted($class);
        }

        return $kernel->container;
    }

    /**
     * Dispatch an event through the plugin's event dispatcher, with the
     * signature of Symfony's dispatcher. A listener exception reaches the
     * caller unwrapped.
     */
    final public static function dispatch(object $event, ?string $eventName = null): object
    {
        return EventDispatcherRegistrar::resolve(self::container())->dispatch($event, $eventName);
    }

    // ------------------------------------------------------------------
    // Adapter entries, same rule
    // ------------------------------------------------------------------

    /**
     * A service of the plugin's container, read by id: a facade accessor or
     * an id tagged `middag.host_entry`. Never null. An id that is neither
     * throws a `ServiceNotFoundException` that names the tag and
     * `hostEntries()`; any other container exception reaches the caller.
     *
     * @throws KernelBootException      before a boot or after a failed one
     * @throws ServiceNotFoundException when the id is not a facade accessor or a host entry
     */
    final public static function get(string $id): object
    {
        $container = self::container();
        $service = null;
        $unreadable = false;

        try {
            $service = $container->get($id);
        } catch (ServiceNotFoundException $serviceNotFoundException) {
            if ($serviceNotFoundException->getId() !== $id) {
                throw $serviceNotFoundException;
            }

            $unreadable = true;
        }

        // Symfony's message for a private id tells to make it public; the
        // plugin lists the id instead. The original is not chained, so no
        // log carries that advice.
        if ($unreadable) {
            throw new ServiceNotFoundException($id, msg: sprintf(
                'The service "%s" cannot be read through %s::get(): it reads only facade accessors and ids tagged "%s". List the id in %s::hostEntries(), or inject the service.',
                $id,
                self::pluginClass(),
                HostVisibilityPass::HOST_ENTRY_TAG,
                self::pluginClass(),
            ));
        }

        if (!\is_object($service)) {
            throw new LogicException(sprintf('The service "%s" of %s is not an object.', $id, self::pluginClass()));
        }

        return $service;
    }

    /**
     * Replace a facade accessor's instance for the resolutions to come, in
     * this plugin's container only.
     *
     * @throws LogicException      when `$id` is not a facade accessor
     * @throws KernelBootException before a boot or after a failed one
     */
    final public static function swap(string $id, object $instance): void
    {
        self::service(FacadeSwapRegistry::class, FacadeSwapPass::REGISTRY_ID)->swap($id, $instance);

        // The facade slot caches what it resolved: drop it, so the facade root
        // reads the swapped instance too.
        static::facadeBase()::clearResolvedInstance($id);
    }

    /**
     * Activation. It never boots: WordPress includes the plugin file after
     * `plugins_loaded` in the activation request. On each site it activates
     * ({@see activateSite()}), it brings the schema up to date, deletes the
     * rewrite fingerprint so the next `init` flushes the plugin's rules,
     * deletes the recurring state so the next reconcile writes the plan,
     * schedules again the WP-Cron messages the deactivation parked (WP-010),
     * schedules the daily session sweep (WP-013), then runs the plugin's
     * {@see onActivate()}.
     *
     * WordPress passes `$networkWide` to the activation hook: a network
     * activation on multisite activates every site of the network, and a
     * site created later is activated when WordPress initializes it
     * (WP-011, "Multisite").
     */
    final public static function activate(bool $networkWide = false): void
    {
        $scope = $networkWide ? NetworkSupport::CURRENT_NETWORK : null;

        // Two passes: every site gets its schema and the plugin's step before
        // any site schedules anything, so a plugin step that throws on one
        // site of a network leaves no released message or event on another.
        $sites = self::sitesOf($scope);
        self::onEachSite($sites, self::prepareSite(...));
        self::onEachSite($sites, self::scheduleSite(...));

        // A site whose activation failed when WordPress created it is
        // activated now: its notice goes.
        if (NetworkSupport::isMultisite()) {
            (new WpSiteActivationNotice(self::pluginOptions()->componentName))->clear($sites === [] ? [get_current_blog_id()] : $sites);
        }
    }

    /**
     * Deactivation. It reads no container. On each site it deactivates, it
     * clears the container dump, deletes the rewrite fingerprint and the
     * `rewrite_rules` option, so WordPress rebuilds its rules without the
     * plugin's on the next request, clears the session sweep's schedule
     * (WP-013), parks the pending WP-Cron messages and clears the recurring
     * schedule (WP-010), then runs the plugin's {@see onDeactivate()}. A
     * network deactivation on multisite deactivates every site of the
     * network except a site that also activated the plugin by itself, where
     * WordPress keeps it active.
     */
    final public static function deactivate(bool $networkWide = false): void
    {
        if (!$networkWide) {
            self::forEachSite(null, self::deactivateSite(...));

            return;
        }

        // A site that also activated the plugin by itself keeps it active
        // after the network deactivation, so it keeps its queue and sweep.
        $pluginFile = self::pluginOptions()->pluginFile;

        self::forEachSite(NetworkSupport::CURRENT_NETWORK, static function () use ($pluginFile): void {
            if (!NetworkSupport::activeOnSite($pluginFile)) {
                self::deactivateSite();
            }
        });
    }

    /**
     * Uninstall. A plugin that lists an uninstall entry boots once and runs
     * it first. Then, on every site of the network (the one site of a single
     * install), it runs the cleanup that needs no container (the messenger's
     * actions, events, options and failure table, and the dump directory),
     * the plugin's {@see onUninstall()} and the clearing of the session
     * sweep. On a network, a site that fails is logged and the next one runs;
     * on a single install the failure reaches WordPress. It removes the sessions of the plugin, and the version of its tables when none of them is left. It keeps the protected store (`WpPrivateFilesystem`): the files
     * are the plugin's data, which only the plugin may decide to delete.
     *
     * While a transaction is open, of this plugin or of another one, it is
     * refused before its first step: nothing is removed, the request ends with a
     * message that says to try again, and the next deletion runs it. Call it
     * from `uninstall.php`: with `register_uninstall_hook()` WordPress forgets the
     * plugin before the call, and the next deletion would not run it.
     */
    final public static function uninstall(): void
    {
        $options = self::pluginOptions();
        $wpdb = GlobalsSupport::wpdb();

        // Before the first step: later a refusal would come with a part of the
        // plugin already removed.
        try {
            if ($wpdb instanceof wpdb) {
                DdlGuard::look($wpdb, $options->tablePrefix, 'The uninstall', true);
            }
        } catch (WpTransactionOpenException $wpTransactionOpenException) {
            (new WpUninstallRefusal($options->componentName, $options->pluginFile))->stop($wpTransactionOpenException);
        }

        self::duringUninstall($options->tablePrefix, static fn () => self::uninstallEverySite($options));
    }

    /**
     * Clear the adapter's static state and unbind every booted plugin's
     * facade and Model slots. Tests only.
     */
    final public static function resetAll(): void
    {
        foreach (self::$kernels as $kernel) {
            if ($kernel instanceof self) {
                $kernel->unbindSlots();
            }
        }

        self::$kernels = [];
        self::$serving = null;
        self::$mainHandled = false;
        self::$shutdownGuard = false;
        self::$uninstalling = [];
        WpRequestId::reset();
    }

    /**
     * Claim the main request for a component whose registered handler
     * WordPress dispatched: the admin page entry on `admin_init`, the matched
     * front route on `template_redirect`, the outermost REST route. The first
     * claim of the process records the serving plugin and gets the main
     * request; every later claim, by any plugin or by the same one again (a
     * duplicated handling), gets a sub-request.
     *
     * @internal called by the entries
     */
    final public static function claimMainRequest(string $component): bool
    {
        if (self::$mainHandled) {
            return false;
        }

        self::$mainHandled = true;
        self::$serving = $component;

        return true;
    }

    /**
     * Claim the fatal error guard of the process: true the first time, for
     * the serving plugin's main request, false for every later claim
     * (WP-009, rule 16).
     *
     * @internal called by {@see FatalErrorGuard}
     */
    final public static function claimShutdownGuard(): bool
    {
        if (self::$shutdownGuard) {
            return false;
        }

        self::$shutdownGuard = true;

        return true;
    }

    /**
     * Whether the uninstall of the plugin with this table prefix runs now. It is
     * of this copy of the library and of that plugin only.
     *
     * @internal called by {@see DdlGuard}
     */
    final public static function isUninstalling(string $tablePrefix): bool
    {
        return isset(self::$uninstalling[$tablePrefix]);
    }

    /**
     * The component recorded as the serving plugin, or null before a
     * registered handler was reached.
     *
     * @internal
     */
    final public static function servingComponent(): ?string
    {
        return self::$serving;
    }

    /**
     * The diagnostic checks the plugin's options imply, run by the boot
     * report and `doctor` after the kernel check (WP-010, rule 22): the
     * failure table check when the plugin has a failure table, and the
     * permalink check. It reads no container to build them, so a plugin whose
     * boot failed still reports a missing table; the permalink check counts
     * the front routes of the booted plugin when it runs.
     *
     * @return list<DiagnosticCheckInterface>
     */
    final public static function diagnosticChecks(): array
    {
        $table = self::pluginOptions()->failureTable;
        $wpdb = GlobalsSupport::wpdb();

        $checks = $table === null || !$wpdb instanceof wpdb ? [] : [new FailureTableCheck($wpdb, $table)];
        $checks[] = new PermalinkStructureCheck(static fn (): int => self::frontRouteCount());

        return $checks;
    }

    /**
     * The plugin's component context.
     *
     * @throws KernelBootException before the boot built it
     */
    final public function component(): HostComponentContextInterface
    {
        return $this->component ?? throw KernelBootException::notBooted(static::class);
    }

    // ------------------------------------------------------------------
    // What the plugin supplies
    // ------------------------------------------------------------------

    abstract protected static function plugin(): WpPluginOptions;

    /**
     * @return class-string<AbstractFacade> the plugin's facade base, with its own facade slot
     */
    abstract protected static function facadeBase(): string;

    /**
     * @return class-string<HookFacade> the plugin's hook facade, in the facade base slot
     */
    abstract protected static function hookFacade(): string;

    /**
     * @return class-string<Model> the plugin's Model base, which owns its Model slot
     */
    abstract protected static function modelBase(): string;

    abstract protected static function messengerOptions(): MessengerOptions;

    /**
     * The module rows discovery reads, each handed to the framework's
     * `ServiceDiscovery`: the root directory, its PSR-4 namespace, and
     * optionally the `exclude` globs (relative to the source directory;
     * `ServiceDiscovery::DEFAULT_EXCLUDE` when absent) and the
     * `sourceDirectory` under the root (`src` when absent). Every concrete
     * `AbstractModule` discovery finds there is a module: the framework's
     * module loader composes it at build step 5, and boot step 6 runs its
     * `register()` then its `boot()` in dependency order.
     *
     * @return list<array{0: string, 1: string, exclude?: list<string>, sourceDirectory?: string}>
     */
    abstract protected static function moduleDirectories(): array;

    /**
     * The plugin's entry hooks. Runs once, after a good boot; every hook goes
     * through {@see on()} or {@see shortcode()}, so a failure here leaves none.
     */
    abstract protected function wire(): void;

    /**
     * @return list<class-string> classes carrying the schema attributes
     */
    protected static function schemaClasses(): array
    {
        return [];
    }

    /**
     * @return list<string> the plugin's ids read by id
     */
    protected static function hostEntries(): array
    {
        return [];
    }

    /**
     * The plugin's explicit definitions.
     */
    protected static function services(ContainerBuilder $builder): void {}

    /**
     * The plugin's activation step. It runs after the schema upgrade, with
     * plain objects only: the container does not exist in the activation
     * request.
     */
    protected static function onActivate(): void {}

    /**
     * The plugin's own step of a schema upgrade, on the site switched to: it
     * runs inside the upgrade's lock when the stored schema version is lower
     * than `schemaVersion`, before the adapter compares the declared tables
     * with the live ones and applies anything. On an install (stored version
     * 0) it runs only when a declared table already exists, with
     * `$fromVersion` 0. The lock passes to another request after 120 seconds:
     * the step must fit in that window. A type or default change of an existing column, which
     * the adapter refuses, is applied here (`ALTER TABLE ... MODIFY ...`)
     * through `$connection`, whose dialect gives the physical table name.
     * When it throws, the version stays and the next request runs it again
     * with the same `$fromVersion`, so it must be idempotent. It reads no
     * container: the boot runs it at step 3, the activation before
     * `onActivate()`.
     */
    protected static function beforeSchemaUpgrade(int $fromVersion, int $toVersion, WpdbConnectionAdapter $connection): void {}

    /**
     * The plugin's own deactivation work, run on each site the plugin is
     * deactivated on, after the adapter's (WP-011, lifecycle). Static: the
     * container is not read.
     */
    protected static function onDeactivate(): void {}

    /**
     * The plugin's uninstall step, with plain objects only, after the
     * library's own cleanup. The library never deletes the protected store:
     * a plugin that keeps no data after uninstall deletes the files it
     * wrote here, through `new WpPrivateFilesystem(<plugin slug>, <its
     * privateDirectory>)` and `delete()` for each path it knows, so no
     * symbolic link is followed. The site's store segment option
     * (`WpPrivateFilesystem::SEGMENT_OPTION`) is shared by every plugin and
     * stays.
     */
    protected static function onUninstall(): void {}

    // ------------------------------------------------------------------
    // Used by wire()
    // ------------------------------------------------------------------

    final protected function on(string $hook, Closure $callback, int $priority = 10, int $acceptedArgs = 1): void
    {
        HookSupport::addAction($hook, $callback, $priority, $acceptedArgs);
    }

    final protected function shortcode(string $tag, Closure $callback): void
    {
        ShortcodeSupport::add($tag, $callback);
    }

    /**
     * Run `$step` on every site of the current network
     * ({@see NetworkSupport::CURRENT_NETWORK}) or of every network
     * ({@see NetworkSupport::EVERY_NETWORK}) on multisite; with null, or off
     * multisite, on the current site only.
     *
     * @param null|NetworkSupport::* $scope
     * @param callable(): void       $step
     */
    private static function forEachSite(?string $scope, callable $step): void
    {
        self::onEachSite(self::sitesOf($scope), $step);
    }

    /**
     * The sites of `$scope`; none (the current site only) for null or off
     * multisite.
     *
     * @param null|NetworkSupport::* $scope
     *
     * @return list<int>
     */
    private static function sitesOf(?string $scope): array
    {
        return $scope === null ? [] : NetworkSupport::sites($scope === NetworkSupport::EVERY_NETWORK);
    }

    /**
     * Run `$step` on each site of `$sites`, or on the current site when the
     * list is empty.
     *
     * @param list<int>        $sites
     * @param callable(): void $step
     */
    private static function onEachSite(array $sites, callable $step): void
    {
        if ($sites === []) {
            $step();

            return;
        }

        foreach ($sites as $siteId) {
            NetworkSupport::onSite($siteId, $step);
        }
    }

    /**
     * The whole activation of the current site.
     */
    private static function activateSite(): void
    {
        self::prepareSite();
        self::scheduleSite();
    }

    /**
     * The first pass of an activation: the schema, the options that make the
     * next boot rebuild its state, and the plugin's step.
     */
    private static function prepareSite(): void
    {
        $options = self::pluginOptions();

        self::upgradeSchema($options);

        // A reinstall whose schema version survived the uninstall is not
        // behind, and the uninstall dropped the failure table.
        if ($options->failureTable !== null && $options->schemaVersion > 0) {
            WpSchemaUpgrader::forPlugin($options, static::schemaClasses())->ensureFailureTable();
        }

        delete_option(self::rewriteFingerprintOption($options));
        delete_option($options->componentName . WpRecurringScheduler::STATE_SUFFIX);

        // The plugin's step runs after the schema, which it may need, and
        // before anything is scheduled: when it throws, WordPress leaves the
        // plugin inactive with its tables and version only, no event, and the
        // next activation runs again from the start (the schema step skips a
        // site that is not behind).
        static::onActivate();
    }

    /**
     * The second pass of an activation: the parked messages are scheduled
     * again and the session sweep is scheduled.
     */
    private static function scheduleSite(): void
    {
        $options = self::pluginOptions();

        WpRedelivery::unpark($options->componentName);

        $sweep = WpSessionGarbageCollector::hookFor($options->componentName);

        if (CronSupport::nextScheduled($sweep) === false) {
            CronSupport::scheduleEvent(time(), 'daily', $sweep);
        }
    }

    /**
     * @param callable(): void $work
     */
    private static function duringUninstall(string $tablePrefix, callable $work): void
    {
        $before = self::$uninstalling;
        self::$uninstalling[$tablePrefix] = true;

        try {
            $work();
        } finally {
            self::$uninstalling = $before;
        }
    }

    private static function uninstallEverySite(WpPluginOptions $options): void
    {
        // Only a plugin that lists an uninstall entry boots, and it boots
        // first: the boot runs the schema step and schedules the session
        // sweep, so the cleanup that follows removes what it wrote.
        if (\in_array(PluginUninstallInterface::class, static::hostEntries(), true)) {
            self::runUninstallEntry($options);
        }

        // The plugin's files are shared by every network of the install.
        $sites = self::sitesOf(NetworkSupport::EVERY_NETWORK);

        if ($sites === []) {
            self::uninstallSite($options);

            return;
        }

        foreach ($sites as $siteId) {
            // WordPress deletes the plugin after this request, so a site that
            // is not cleaned now never is: one that fails does not keep the
            // others from it.
            try {
                NetworkSupport::onSite($siteId, static fn () => self::uninstallSite($options));
            } catch (Throwable $throwable) {
                LoggerWithoutContainer::create()->error('The uninstall of the plugin {plugin} failed on the site {site}; the next sites go on: {exception}', [
                    'plugin' => $options->componentName,
                    'site' => $siteId,
                    'exception' => $throwable,
                ]);
            }
        }
    }

    /**
     * The uninstall of the current site: the cleanup that needs no container,
     * the plugin's step, and then what a boot during it may have written, which
     * goes also when that step throws: the session sweep, the sessions and, when
     * no table of the plugin is left, the version of the tables.
     */
    private static function uninstallSite(WpPluginOptions $options): void
    {
        self::removeWithoutContainer($options);

        try {
            static::onUninstall();
        } finally {
            CronSupport::clearScheduledHook(WpSessionGarbageCollector::hookFor($options->componentName));
            delete_option(self::versionStartedOption($options->componentName));

            if (!self::hasTablesLeft($options)) {
                delete_option($options->versionOption());
            }

            if (GlobalsSupport::wpdb() instanceof wpdb) {
                (new WpSessionGarbageCollector(new WpComponentContext($options->componentName, '')))->removeAll();
            }
        }
    }

    private static function deactivateSite(): void
    {
        $options = self::pluginOptions();

        self::lifecycleCache($options)?->clear();

        WpRedelivery::park($options->componentName);
        WpRecurringScheduler::clear($options->componentName);

        CronSupport::clearScheduledHook(WpSessionGarbageCollector::hookFor($options->componentName));

        delete_option(self::rewriteFingerprintOption($options));
        delete_option('rewrite_rules');

        static::onDeactivate();
    }

    /**
     * The network hooks of a plugin on multisite (WP-011, "Multisite"),
     * added before the boot and without the container, so a failed boot
     * keeps them:
     *
     * - `wp_initialize_site`, after WordPress created the site's tables
     *   (priority 100): a site created while the plugin is active on the
     *   network is activated;
     * - `wp_uninitialize_site`, before WordPress drops the site's tables
     *   (priority 5): the adapter's container-free cleanup runs on the site;
     * - `wpmu_drop_tables`: the plugin's schema tables are dropped with the
     *   site's own.
     */
    private static function registerNetworkHooks(WpPluginOptions $options): void
    {
        if (!NetworkSupport::isMultisite()) {
            return;
        }

        $failures = new WpSiteActivationNotice($options->componentName);
        $failures->register();

        // WordPress created the site before this action and cannot refuse it
        // here: an exception would end wp_insert_site() half way. What the
        // activation throws on the new site is logged and shown to the network
        // admin instead; the site's state is what an aborted activation leaves.
        HookSupport::addAction('wp_initialize_site', static function (object $site) use ($options, $failures): void {
            if (!NetworkSupport::networkActive($options->pluginFile)) {
                return;
            }

            $siteId = self::siteId($site);

            try {
                NetworkSupport::onSite($siteId, self::activateSite(...));
                $failures->clear([$siteId]);
            } catch (Throwable $throwable) {
                LoggerWithoutContainer::create()->critical('The plugin {plugin} could not activate the new site {site}: {exception}: {message}', [
                    'plugin' => static::class,
                    'site' => $siteId,
                    'exception' => $throwable::class,
                    'message' => $throwable->getMessage(),
                ]);
                $failures->record($siteId);
            }
        }, 100);

        HookSupport::addAction('wp_uninitialize_site', static function (object $site) use ($options, $failures): void {
            $siteId = self::siteId($site);
            // WordPress drops the tables of the site in this request, whatever is answered here.
            NetworkSupport::onSite($siteId, static fn () => self::duringUninstall($options->tablePrefix, static fn () => self::removeWithoutContainer($options)));
            $failures->clear([$siteId]);
        }, 5);

        HookSupport::addFilter('wpmu_drop_tables', static fn (mixed $tables): mixed => \is_array($tables) ? [...$tables, ...self::schemaTables($options)] : $tables);
    }

    /**
     * The repair of a site whose activation failed when WordPress created it
     * (WP-011, "Multisite"): on an admin request to that site, while the
     * plugin is active on the network, the whole activation of the site runs
     * again, before the boot, as the activation does. It reads no request
     * input and no current user: WordPress runs its own network database
     * upgrade on any admin request to a site the same way
     * (`wp-admin/admin.php`). A completed repair takes the site off the list;
     * one that throws is logged and the site stays listed, and the next try
     * waits {@see WpSiteActivationNotice::RETRY_INTERVAL} seconds, so a
     * plugin that keeps failing does not run its activation on every request.
     */
    private static function repairSiteActivation(WpPluginOptions $options): void
    {
        if (!NetworkSupport::isMultisite() || !\function_exists('is_admin') || !is_admin() || !NetworkSupport::networkActive($options->pluginFile)) {
            return;
        }

        $failures = new WpSiteActivationNotice($options->componentName);
        $siteId = get_current_blog_id();

        if (!$failures->lists($siteId) || !$failures->claimRetry()) {
            return;
        }

        try {
            self::activateSite();
            $failures->clear([$siteId]);
            $failures->releaseRetry();
        } catch (Throwable $throwable) {
            LoggerWithoutContainer::create()->critical('The plugin {plugin} could not repair the activation of the site {site}: {exception}: {message}', [
                'plugin' => static::class,
                'site' => $siteId,
                'exception' => $throwable::class,
                'message' => $throwable->getMessage(),
            ]);
        }
    }

    private static function siteId(object $site): int
    {
        $id = $site->blog_id ?? $site->id ?? 0;

        return is_numeric($id) ? (int) $id : 0;
    }

    /**
     * The physical names of the plugin's schema tables on the current site.
     *
     * @return list<string>
     */
    private static function schemaTables(WpPluginOptions $options): array
    {
        if ($options->schemaVersion <= 0) {
            return [];
        }

        $wpdb = GlobalsSupport::wpdb();

        if (!$wpdb instanceof wpdb) {
            return [];
        }

        $names = new WpTableNames($wpdb, $options->tablePrefix);

        return array_values(array_map(
            $names->physical(...),
            (new SchemaBuilder())->loadFromClasses(static::schemaClasses())->tables(),
        ));
    }

    /**
     * Whether a table of the plugin is still on the site. While one is, its version
     * stays: from version 0, a reinstall would run over the data that is there a
     * step of the plugin that is not to be repeated. A database that does not
     * answer counts as one left.
     */
    private static function hasTablesLeft(WpPluginOptions $options): bool
    {
        $wpdb = GlobalsSupport::wpdb();

        if (!$wpdb instanceof wpdb) {
            return true;
        }

        foreach (self::schemaTables($options) as $table) {
            $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));

            if ($found !== null || $wpdb->last_error !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * The library's uninstall cleanup that needs no container: the messenger's
     * tables, options and actions, the container dump, the rewrite
     * fingerprint and the site's claim of an activation repair.
     */
    private static function removeWithoutContainer(WpPluginOptions $options): void
    {
        WpMessengerUninstaller::uninstall($options->componentName, $options->failureTable, $options->tablePrefix);
        (new CronEventMemory($options->componentName))->removeEvents();
        self::lifecycleCache($options)?->remove();
        delete_option(self::rewriteFingerprintOption($options));
        (new WpSiteActivationNotice($options->componentName))->releaseRetry();
    }

    /**
     * Boot and run the plugin's `PluginUninstallInterface` entry when it has
     * one. A failed boot or a throwing entry is logged, never rethrown, so
     * WordPress still deletes the plugin's files (WP-011, lifecycle).
     */
    private static function runUninstallEntry(WpPluginOptions $options): void
    {
        self::init();

        try {
            $entry = self::get(PluginUninstallInterface::class);
        } catch (ServiceNotFoundException) {
            return;
        } catch (Throwable $throwable) {
            LoggerWithoutContainer::create()->error('The plugin {plugin} did not boot on uninstall; its uninstall entry did not run: {message}', [
                'plugin' => $options->componentName,
                'message' => $throwable->getMessage(),
            ]);

            return;
        }

        try {
            if ($entry instanceof PluginUninstallInterface) {
                $entry->uninstall();
            }
        } catch (Throwable $throwable) {
            LoggerWithoutContainer::create()->error('The uninstall entry of the plugin {plugin} failed: {exception}', [
                'plugin' => $options->componentName,
                'exception' => $throwable,
            ]);
        }
    }

    /**
     * The front routes of the booted plugin, or none when it did not boot.
     */
    private static function frontRouteCount(): int
    {
        try {
            $registrar = self::get(PublicRouteRegistrar::class);
        } catch (Throwable) {
            return 0;
        }

        return $registrar instanceof PublicRouteRegistrar ? $registrar->routeCount() : 0;
    }

    // ------------------------------------------------------------------
    // Boot
    // ------------------------------------------------------------------

    /**
     * The boot sequence. Each step runs in this order; a throw from any of them
     * is a boot failure that {@see init()} catches.
     */
    private function boot(): void
    {
        // 1. The environment hint, raw, before any build.
        Environment::reportHostHint(WpEnvironment::hint());

        $options = self::pluginOptions();
        $this->options = $options;

        // 2. The library version guard, before the container (WP-011,
        //    "Library versions across plugins"): the notice hook is added now,
        //    so a failed boot still shows it. The guard never throws.
        $notice = new WpLibraryVersionNotice($options->componentName, $this->vendorDirectory($options));
        $notice->register();
        $notice->reconcile((new LibraryVersionGuard(LoggerWithoutContainer::create(), $notice))->check($options->componentName, $this->vendorDirectory($options)));

        (new WpTestSiteNotice($options->componentName, WpEnvironment::hint()))->register();
        (new WpTransactionFormatNotice($options->componentName, $options->tablePrefix))->register();

        // 3. Schema upgrade, before any hook is added. A page does not wait for
        //    the upgrade of another request, and does not stop for it.
        try {
            self::upgradeSchema($options);
        } catch (WpSchemaUpgradeRunningException) {
            self::tellTablesOfBefore($options, 'another request or command is upgrading them');
        } catch (WpTransactionOpenException $wpTransactionOpenException) {
            // Past the start, it is the plugin's own step that left one open.
            if (!$wpTransactionOpenException->nothingDone) {
                throw $wpTransactionOpenException;
            }

            self::tellTablesOfBefore($options, 'a transaction is open, and the upgrade would save it before its end');
        }

        // 4. Container: the component context, then the build.
        $this->component = new WpComponentContext(
            $options->componentName,
            $this->pluginVersion($options->pluginFile),
            \dirname($options->pluginFile),
        );

        $debug = WpDebug::fromConstants()->enabled;
        $cache = $this->containerCache($this->component, $options, $debug);
        $container = $cache instanceof WpContainerCache ? $cache->load() : null;

        // A dump another user owns, or the group or others can write, is
        // neither included nor written over: the plugin compiles in memory,
        // with the warning and the notice of a missing directory.
        if (!$container instanceof SymfonyContainerInterface && $cache instanceof WpContainerCache && $cache->refusesDump()) {
            $cache = null;
        }

        if (!$container instanceof SymfonyContainerInterface) {
            $container = $this->build($this->component, $options, $cache instanceof WpContainerCache && $debug);

            if ($cache instanceof WpContainerCache) {
                $this->dump($container, $cache, $debug);
            }
        }

        $container->set(self::class, $this);

        // The plugin's bearer check is read here, at run time, never compiled
        // into the dump (WP-008, rule 7): bound before anything reads the
        // authenticator.
        $bearerTokenCheck = $container->get(WpBearerTokenCheck::class);

        if (!$bearerTokenCheck instanceof WpBearerTokenCheck) {
            throw new LogicException(sprintf('The service "%s" of %s is not a %s.', WpBearerTokenCheck::class, static::class, WpBearerTokenCheck::class));
        }

        $bearerTokenCheck->bind($options->bearerTokenCheck);

        $this->container = $container;

        // The hook snapshot, before anything the boot registers (WP-011,
        // "Hook snapshot"): a failure from here on takes those hooks back.
        $this->snapshot = WpHookSnapshot::take();

        // 5. The plugin's facade slot and Model slot, each its own.
        $this->bindSlots($container);

        // 6. Modules, register() then boot() in dependency order, then the
        //    hook classes no discovered module lists in HOOKS.
        $modules = $container->get(WpModules::class);

        if (!$modules instanceof WpModules) {
            throw new LogicException(sprintf('The service "%s" of %s is not a %s.', WpModules::class, static::class, WpModules::class));
        }

        $failurePolicy = $container->get(BootFailurePolicyInterface::class);

        if (!$failurePolicy instanceof BootFailurePolicyInterface) {
            throw new LogicException(sprintf('The service "%s" of %s is not a %s.', BootFailurePolicyInterface::class, static::class, BootFailurePolicyInterface::class));
        }

        $modules->run($container, $failurePolicy);

        $hookRegisters = $container->get(WpHookRegisters::class);

        if (!$hookRegisters instanceof WpHookRegisters) {
            throw new LogicException(sprintf('The service "%s" of %s is not a %s.', WpHookRegisters::class, static::class, WpHookRegisters::class));
        }

        $hookRegisters->register($modules->hookRegisters());

        // 7. Library hooks: the messenger first, so a missing Action Scheduler
        //    fails the boot before any library hook of this step (WP-010); then
        //    the session's login and logout rotation and its sweep (WP-013).
        //    Each resolves its services lazily, so the boot builds none.
        $messengerHooks = $container->get(WpMessengerHooks::class);

        if (!$messengerHooks instanceof WpMessengerHooks) {
            throw new LogicException(sprintf('The service "%s" of %s is not a %s.', WpMessengerHooks::class, static::class, WpMessengerHooks::class));
        }

        $messengerHooks->register();

        $sessionHooks = $container->get(WpSessionHooks::class);

        if (!$sessionHooks instanceof WpSessionHooks) {
            throw new LogicException(sprintf('The service "%s" of %s is not a %s.', WpSessionHooks::class, static::class, WpSessionHooks::class));
        }

        $sessionHooks->register();

        // The privacy tool of WordPress reaches the places of personal data that
        // the modules declare. With none, nothing is built.
        $personalData = $container->get(PersonalData::class);

        if ($personalData instanceof PersonalData && $personalData->names() !== []) {
            $privacy = $container->get(PrivacyRegistrar::class);

            if (!$privacy instanceof PrivacyRegistrar) {
                throw new LogicException(sprintf('The service "%s" of %s is not a %s.', PrivacyRegistrar::class, static::class, PrivacyRegistrar::class));
            }

            $privacy->register();
        }

        // 8. Entries. Where the framework checks the capabilities that the
        //    routes require, building the kernel is the check: done here, a
        //    wrong one fails the boot, and not a hook of WordPress later.
        if (\in_array(Environment::getEnvironment(), ['dev', 'test'], true)) {
            $container->get(HttpKernelFactory::KERNEL_ID);
        }

        $this->wire();

        // A plugin without a dump says so once, after a good boot.
        if (!$cache instanceof WpContainerCache) {
            $this->warnInMemory($options);
        } else {
            (new WpContainerCacheHealth($options->componentName, (string) self::containerDirectory($options)))->register();
        }

        $this->markVersion();
    }

    /**
     * The cold build, in the documented order (WP-011, "Build order").
     */
    private function build(WpComponentContext $component, WpPluginOptions $options, bool $trackResources): ContainerBuilder
    {
        $builder = new ContainerBuilder();
        $builder->setResourceTracking($trackResources);

        // 1. The kernel is the only synthetic id.
        $builder->register(self::class)
            ->setSynthetic(true)
            ->addTag(HostVisibilityPass::HOST_ENTRY_TAG);

        // 2. The WordPress bindings.
        (new WpBootstrap($component, $options))->configure($builder);

        // 3. The messenger.
        MessengerDefinitions::register($builder);
        MessengerConfigurator::configure($builder, static::messengerOptions());

        // 4. Discovery over each module row.
        $facades = [];
        $before = array_fill_keys(array_keys($builder->getDefinitions()), true);

        foreach (static::moduleDirectories() as $row) {
            $found = ServiceDiscovery::register(
                $builder,
                $row[0],
                $row[1],
                $row['exclude'] ?? ServiceDiscovery::DEFAULT_EXCLUDE,
                $row['sourceDirectory'] ?? 'src',
            );
            array_push($facades, ...$found);
        }

        // 5. The module loader over the modules discovery found: each
        //    extension, then its build(); it writes the enabled classes, in
        //    dependency order, for boot step 6 on both paths.
        $discovered = array_map(
            static fn (Definition $definition): ?string => $definition->getClass(),
            array_diff_key($builder->getDefinitions(), $before),
        );
        //    The discovered definitions a module left out owns are removed,
        //    so its classes never compile without its extension. Every
        //    discovered module is written too, enabled or not, so the HOOKS
        //    of a module left out never register.
        $modules = WpModules::discovered($discovered);
        $loader = new ModuleLoader($modules);
        $enabled = $loader->applyTo($builder);
        WpModules::removeLeftOut($builder, $discovered, $modules, array_map(static fn (AbstractModule $module): string => $module::class, $enabled));
        $builder->setParameter(WpModules::DISCOVERED_PARAMETER, $modules);

        // 6. The plugin's explicit definitions win over discovery.
        static::services($builder);

        // 7. The framework defaults, each guarded so a binding above wins.
        array_push($facades, ...FrameworkDefaults::register($builder, [...$facades, static::hookFacade()], false));

        // The boot reads the policy of a module that fails, the plugin's when it
        // registers one. An alias carries no tag.
        $builder->setDefinition(BootFailurePolicyInterface::class, (clone $builder->findDefinition(BootFailurePolicyInterface::class))->addTag(HostVisibilityPass::HOST_ENTRY_TAG));

        // 8. The plugin's host entries.
        foreach (static::hostEntries() as $id) {
            $builder->getDefinition($id)->addTag(HostVisibilityPass::HOST_ENTRY_TAG);
        }

        // 9. The facade check: every facade class, the hook facade included.
        $facades = (new WpFacadeLoader(static::class, static::facadeBase(), static::hookFacade(), $facades))->getDefinitions();

        // 10. The framework passes and the event dispatcher, last before the compile.
        KernelPasses::register($builder, $facades);
        WpAccessCheck::publish($builder);

        // The marks do not survive the compile.
        $leftOut = ServiceDiscovery::leftOut($builder);

        // 11. Compile; the dump follows (WP-011, "Compiled container and its dump").
        $builder->compile();

        // 12. The access check reads the compiled container, after every
        //     compiler pass: no plugin pass can rewrite the gate after it.
        WpAccessCheck::verify($builder);

        // Once per compile: a boot from the dump repeats nothing.
        $off = $loader->off();
        $logger = $leftOut === [] && $off === [] ? null : $builder->get(LoggerInterface::class);

        if ($logger instanceof LoggerInterface && $leftOut !== []) {
            $logger->warning('[boot] Left out in production, by #[When] or #[WhenNot]: {classes}', ['classes' => implode(', ', $leftOut)]);
        }

        if ($logger instanceof LoggerInterface && $off !== []) {
            $logger->warning('[boot] Modules that are off: {modules}', ['modules' => implode('; ', array_map(static fn (int|string $name, string $why): string => $name . ' (' . $why . ')', array_keys($off), $off))]);
        }

        $reports = $builder->hasDefinition(ErrorReports::class) ? $builder->get(ErrorReports::class) : null;

        if ($reports instanceof ErrorReports) {
            $reports->warnWithoutDestination();
        }

        return $builder;
    }

    /**
     * The dump of this plugin, or null when it compiles in memory: no
     * usable directory, or a library fingerprint that cannot be computed.
     */
    private function containerCache(WpComponentContext $component, WpPluginOptions $options, bool $debug): ?WpContainerCache
    {
        $fingerprint = WpLibraryFingerprint::of($this->vendorDirectory($options));
        $basePath = realpath(\dirname($options->pluginFile));

        if ($fingerprint === null || $basePath === false) {
            return null;
        }

        $cache = new WpContainerCache(
            $component,
            self::containerDirectory($options),
            WpContainerCache::keyFor($component->componentName(), $component->assetVersion(), Environment::isStaging() ? 'staging' : Environment::getEnvironment(), $debug, $basePath, $fingerprint),
            $debug,
        );

        return $cache->ensureDirectory() ? $cache : null;
    }

    /**
     * Dump the compiled container, then prune the other keys. A dump that
     * fails leaves the compiled container serving this request.
     */
    private function dump(ContainerBuilder $builder, WpContainerCache $cache, bool $debug): void
    {
        try {
            $code = (new PhpDumper($builder))->dump(['class' => $cache->className(), 'debug' => $debug]);
            $cache->write(\is_string($code) ? $code : '', $builder->getResources());
            $cache->prune();
        } catch (Throwable $throwable) {
            LoggerWithoutContainer::create()->warning('The plugin {plugin} could not dump its container and compiles it on every request: {exception}', [
                'plugin' => static::class,
                'exception' => $throwable::class,
            ]);
        }
    }

    /**
     * One `warning` per process (the boot runs once) and, without a
     * directory, the administrator notice that names the setting.
     */
    private function warnInMemory(WpPluginOptions $options): void
    {
        LoggerWithoutContainer::create()->warning('The plugin {plugin} has no usable container dump directory or library fingerprint and compiles its container on every request.', [
            'plugin' => static::class,
        ]);

        (new WpContainerCacheNotice($options->componentName))->register();
    }

    /**
     * The dump for clear() and remove(): the key does not matter, both act on
     * every dump file of this plugin in the directory.
     */
    private static function lifecycleCache(WpPluginOptions $options): ?WpContainerCache
    {
        $directory = self::containerDirectory($options);

        if ($directory === null) {
            return null;
        }

        return new WpContainerCache(
            new WpComponentContext($options->componentName, '0', \dirname($options->pluginFile)),
            $directory,
            str_repeat('0', 16),
            false,
        );
    }

    private static function containerDirectory(WpPluginOptions $options): ?string
    {
        if ($options->containerDirectory !== null) {
            return $options->containerDirectory;
        }

        return WpContainerCache::defaultDirectory($options->pluginSlug());
    }

    private function vendorDirectory(WpPluginOptions $options): string
    {
        return $options->vendorPath();
    }

    /**
     * Bind the plugin's facade slot to its container and set its Model slot:
     * the connection, the cast resolver and the event dispatcher. An occupied
     * slot is replaced with a warning by the framework, never refused.
     */
    private function bindSlots(ContainerInterface $container): void
    {
        $facadeBase = static::facadeBase();
        $modelBase = static::modelBase();

        $this->slotsBound = true;
        $facadeBase::setFacadeContainer($container);

        $modelBase::setConnectionResolver(new WpModelConnectionResolver(static function () use ($container): ConnectionAdapterInterface {
            $connection = $container->get(ConnectionAdapterInterface::class);

            if (!$connection instanceof ConnectionAdapterInterface) {
                throw new LogicException(sprintf('The service "%s" is not a %s.', ConnectionAdapterInterface::class, ConnectionAdapterInterface::class));
            }

            return $connection;
        }));
        $modelBase::setCastResolver($container);
        $modelBase::setEventDispatcher(EventDispatcherRegistrar::resolve($container));
    }

    /**
     * Unbind what {@see bindSlots()} set, so a failed boot leaves no slot.
     */
    private function unbindSlots(): void
    {
        if (!$this->slotsBound) {
            return;
        }

        static::facadeBase()::clearResolvedInstances();
        static::facadeBase()::setFacadeContainer(null);
        static::modelBase()::resetSlot();
        $this->slotsBound = false;
    }

    /**
     * Every page of the site passes here until the upgrade ends, so the log
     * gets one line for each minute.
     */
    private static function tellTablesOfBefore(WpPluginOptions $options, string $why): void
    {
        $told = $options->componentName . '_upgrade_told';

        if (TransientSupport::get($told) === false) {
            TransientSupport::set($told, 1, 60);
            LoggerWithoutContainer::create()->warning('The plugin {plugin} started with its tables of before: {why}.', ['plugin' => static::class, 'why' => $why]);
        }
    }

    private static function upgradeSchema(WpPluginOptions $options): void
    {
        if ($options->schemaVersion <= 0) {
            return;
        }

        $upgrader = WpSchemaUpgrader::forPlugin($options, static::schemaClasses(), static::beforeSchemaUpgrade(...));

        if ($upgrader->isBehind()) {
            $upgrader->run();
        }
    }

    /**
     * The failed-boot boundary (WP-011, "Failure"). It removes every hook and
     * shortcode added since the snapshot by the plugin's or the library's
     * files, unbinds the slots, writes one `critical` line without the
     * container and registers the admin notice. The returned failure is
     * remembered, so no later call boots again in the process.
     */
    private function fail(Throwable $cause): KernelBootException
    {
        $failure = KernelBootException::failed(static::class, $cause);

        if ($this->snapshot instanceof WpHookSnapshot && $this->options instanceof WpPluginOptions) {
            $this->snapshot->revert([\dirname($this->options->pluginFile), WpHookSnapshot::libraryDirectory()]);
        }

        $this->unbindSlots();
        $this->snapshot = null;
        $this->container = null;

        LoggerWithoutContainer::create()->critical('The plugin {plugin} failed to boot and is inactive: {exception}: {message}', [
            'plugin' => static::class,
            'exception' => $cause::class,
            'message' => $cause->getMessage(),
        ]);

        (new WpBootFailureNotice($this->options->componentName ?? static::class))->register();

        if ($this->options instanceof WpPluginOptions) {
            $component = $this->options->componentName;
            $this->keepQueuedMessages($component, $failure);
            (new WpBootFailurePrivacy($component))->register();
        }

        return $failure;
    }

    /**
     * The messenger hook of a plugin that did not boot (WP-011, "Failure";
     * WP-010, rule 10), built without the container: on Action Scheduler it
     * rethrows the remembered failure, so the action is marked failed and the
     * reconcile of the next good boot redelivers it; on WP-Cron, which removed
     * the event before it ran, it schedules the message again unless its lease
     * is still pending. The boot failure was already logged once.
     */
    private function keepQueuedMessages(string $component, KernelBootException $failure): void
    {
        HookSupport::addAction(WpMessengerHooks::hookFor($component), static function (mixed $argument = null) use ($component, $failure): void {
            $argument = \is_array($argument) ? $argument : [];

            if (($argument['origin'] ?? null) === WpActionSchedulerTransport::ORIGIN_WP_CRON) {
                WpCronLease::rescheduleAfterFailedBoot($component, $argument);

                return;
            }

            throw $failure;
        }, 10, 1);
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private static function service(string $class, ?string $id = null): object
    {
        $service = self::get($id ?? $class);

        if (!$service instanceof $class) {
            throw new LogicException(sprintf('The service "%s" of %s is not a %s.', $id ?? $class, self::pluginClass(), $class));
        }

        return $service;
    }

    private static function pluginOptions(): WpPluginOptions
    {
        self::pluginClass();

        return static::plugin();
    }

    /**
     * @return class-string<WpKernel>
     *
     * @throws LogicException when the entry is called on WpKernel itself
     */
    private static function pluginClass(): string
    {
        if (static::class === self::class) {
            throw new LogicException(sprintf('%s has no instance: call the entry on the plugin kernel class that extends it.', self::class));
        }

        return static::class;
    }

    /**
     * One line of the log when another version of the plugin than the last one
     * starts on the site, at a level that the log of production has. The option is
     * one of the ones WordPress reads at each page anyway, so this costs no query.
     * A plugin file with no version has none to tell.
     */
    private function markVersion(): void
    {
        $version = $this->component?->assetVersion() ?? self::NO_VERSION;

        if ($version === self::NO_VERSION) {
            return;
        }

        $option = self::versionStartedOption(self::pluginOptions()->componentName);

        // A mark that cannot be kept would come back at each request.
        if (get_option($option) === $version || !update_option($option, $version, true)) {
            return;
        }

        $logger = $this->container?->get(LoggerInterface::class);

        if ($logger instanceof LoggerInterface) {
            $logger->warning('version_started');
        }
    }

    private static function versionStartedOption(string $component): string
    {
        return $component . '_version_started';
    }

    private static function rewriteFingerprintOption(WpPluginOptions $options): string
    {
        return $options->componentName . '_rewrite_fingerprint';
    }

    private function pluginVersion(string $pluginFile): string
    {
        $version = get_file_data($pluginFile, ['Version' => 'Version'])['Version'] ?? '';

        return \is_string($version) && $version !== '' ? $version : self::NO_VERSION;
    }
}
