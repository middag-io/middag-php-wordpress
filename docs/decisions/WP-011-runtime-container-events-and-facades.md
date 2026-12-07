---
title: 'Runtime, container, events and facades: one plugin kernel class per plugin over the adapter base kernel'
status: accepted
date: 2026-12-04
last-updated: 2026-12-07
lang: en
domains: [wordpress, container, runtime, security]
deciders: [leadership]
decision: 'Each plugin declares final class Kernel extends WpKernel; the adapter base keeps one instance per static::class, owns the boot sequence and its failure boundary (KernelBootException, the plugin left inert, one critical line, an administrator notice), and binds the plugin slots (facade base, PluginModel, Inertia through InertiaRequestListener on the main request); the plugin supplies WpPluginOptions, its messenger options and its entry hooks; services are private except facade accessors and ids tagged middag.host_entry; the compiled container is dumped under a guarded, deny-filed directory keyed by the framework environment and holding no secret; the library version guard reports through admin_notices; every callback outside the kernel is a gated user callback or a system callback of the closed table of WP-008.'
related: [WP-001, WP-003, WP-004, WP-006, WP-007, WP-008, WP-009, WP-010, WP-012, WP-013, middag-php-framework:FW-001, middag-php-framework:FW-007, middag-php-framework:FW-008, middag-php-framework:FW-012, middag-php-framework:FW-013, middag-php-framework:FW-015, middag-php-framework:FW-016, middag-php-framework:FW-020, middag-php-framework:FW-021, middag-php-framework:FW-022, middag-php-framework:FW-023, middag-php-framework:FW-024, middag-php-moodle:MDL-024, middag-php-moodle:MDL-026]
enforced_by:
  mdgstan: []
  docs: []
---

# WP-011: Runtime, container, events and facades: one plugin kernel class per plugin over the adapter base kernel

## Context

A WordPress request loads every active plugin into one PHP process before any of them runs (`wp-settings.php:593` fires `plugins_loaded` after the plugin files are included). Two plugins built on this library therefore share the `Middag\*` classes, the hook tables and the request, and WordPress calls plugin code from many entry points that no kernel owns: REST callbacks, menu pages, `admin-post.php` and `admin-ajax.php` handlers, shortcodes, scheduled actions, activation and uninstall. Seven questions need one answer before any route or port rule makes sense.

- **Who composes the container.** Today the library has an abstract `Kernel` whose `buildContainer()` the plugin implements (`src/Runtime/Kernel.php:68`, `:244`), and a `WpBootstrap` that registers every binding with `setPublic(true)` (`src/Runtime/WpBootstrap.php:47`, `:55`-`:74`).
- **How many kernels a process has.** One per plugin, on every host (FW-016). Today the singleton is a static property of the plugin's subclass, reached through `static::kernel()` (`src/Runtime/Kernel.php:88`-`:127`, `:235`), and nothing fixes where a second plugin's container, facade container, Model connection or text domain lives.
- **What the outside may read.** A compiled Symfony container removes services that nothing injects. Ten lookups in this library read the container by id with `has()` and fall back to `new` or to a silent return: `Kernel.php:289`, `:297`, `:307`; `Support/LogSupport.php:54`, `:61`; `Http/WpRestKernel.php:233`; `Http/ControllerResolver.php:37`; `Http/RequirementResolver.php:55`; `Hook/HookRegistrar.php:93`; `Cron/CronHandler.php:44`.
- **How events and hooks are wired.** No event dispatcher is bound, `Kernel::dispatch()` wraps every failure in a `RuntimeException` (`src/Runtime/Kernel.php:174`-`:187`), `HookRegistrar` walks directories beside `ServiceDiscovery` (`src/Hook/HookRegistrar.php:88`-`:166`), and `WpHostEventBridge` defaults its prefix to `middaglib/` (`src/Bus/WpHostEventBridge.php:46`).
- **Where the compiled container lives.** The dump is PHP code that every request includes, and every directory a plugin can write by default is web-served.
- **What a failed boot does.** A boot runs on `plugins_loaded` for every request. An exception that leaves it is a fatal error of the whole site, not of the plugin.
- **Who decides who is logged in, and who may call what** outside any route.

The framework ADRs fix the container contract (FW-012, FW-022), the per-plugin slots and the version guard (FW-016), the gate and the ports (FW-020, FW-024). This record fixes how the WordPress library and the consuming plugin use them. It owns the plugin kernel, the boot sequence and its failure, the build order, the dump, the version notice and the two-plugin tests. WP-007 (HTTP entry), WP-008 (access and the callback table), WP-010 (messenger), WP-012 (infrastructure ports) and WP-013 (session) own the pieces they name.

## Decision

### The plugin kernel class

Each plugin declares one class, `final class Kernel extends \Middag\WordPress\Runtime\WpKernel`. Its name and namespace are the plugin's; its shape is the contract. The adapter's base kernel owns the boot sequence, the build order, the dump and the failure boundary; the plugin class supplies values and its entry hooks:

```php
namespace Acme\Orders;

use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Runtime\WpPluginOptions;

final class Kernel extends WpKernel
{
    protected static function plugin(): WpPluginOptions
    {
        return new WpPluginOptions(
            pluginFile: \dirname(__DIR__) . '/acme-orders.php',
            componentName: 'acme-orders',
            tablePrefix: 'acme_orders_',
            schemaVersion: 3,
            capabilities: new WpCapabilityMap(self::CAPABILITIES, own: array_values(self::CAPABILITIES)),
            failureTable: true,
            containerDirectory: \defined('ACME_ORDERS_CONTAINER_DIR') ? ACME_ORDERS_CONTAINER_DIR : null,
        );
    }

    protected static function facadeBase(): string { return PluginFacade::class; }
    protected static function hookFacade(): string { return PluginHookFacade::class; }
    protected static function modelBase(): string { return PluginModel::class; }
    protected static function schemaClasses(): array { return [OrderTable::class]; }
    protected static function moduleDirectories(): array { return [[\dirname(__DIR__), 'Acme\\Orders\\']]; }
    protected static function hostEntries(): array { return [OrdersShortcode::class, ExportOrders::class, SyncOrders::class]; }

    protected static function messengerOptions(): MessengerOptions
    {
        return new MessengerOptions(
            transports: [
                'async' => new TransportOptions(dsn: 'wp-action-scheduler://default'),
                'failed' => new TransportOptions(dsn: 'wp-failure://default?table=acme_orders_messenger_failures'),
            ],
            failureTransport: 'failed',
        );
    }

    /** Entry hooks. Runs once, after a good boot; every hook goes through on() so a failure here registers nothing. */
    protected function wire(): void
    {
        $this->on('init', static fn () => static::get(PublicRouteRegistrar::class)->register(), 5);
        $this->on('rest_api_init', static function (): void {
            static::get(RestRouteRegistrar::class)->register();
            static::get(RestRouteAttributeRegistrar::class)->register();
        });
        $this->on('admin_menu', static fn () => static::get(AdminRouteRegistrar::class)->register(self::mainPage(), self::subPages()));
        $this->on('admin_init', static fn () => static::handle());          // admin early entry (WP-007)
        $this->on('template_redirect', static fn () => static::handle());   // front entry (WP-007)

        // User callbacks outside the kernel: the gate decides first (WP-008).
        $this->shortcode('acme_orders', static fn (): string => static::get(WpCallbackGate::class)
            ->isGranted(OrdersShortcode::class, 'render', WpSurface::Front)
            ? static::get(OrdersShortcode::class)->render() : '');
        $this->on('admin_post_acme_orders_export', static function (): void {
            static::get(WpCallbackGate::class)->enforce(ExportOrders::class, 'run', WpSurface::Admin, ['POST']);
            static::get(ExportOrders::class)->run();
        });

        // System callback: an Action Scheduler action. It reads no request input and no current user.
        $this->on('acme_orders_sync', static fn () => static::get(SyncOrders::class)->run());
    }
}
```

The plugin declares its slots once, in three small classes of its own (FW-016, FW-022):

```php
abstract class PluginFacade extends AbstractFacade
{
    protected static function facadeSlot(): string { return self::class; }
}

final class PluginHookFacade extends HookFacade
{
    protected static function facadeSlot(): string { return PluginFacade::class; }
}

abstract class PluginModel extends Model { use OwnsModelSlot; }
```

The plugin main file and `uninstall.php` are a few lines each. The main file registers the Composer autoloader when WordPress includes it; only the kernel boot waits for `plugins_loaded`:

```php
// acme-orders.php
defined('ABSPATH') || exit;
require_once __DIR__ . '/vendor/autoload.php';
require_once __DIR__ . '/vendor/woocommerce/action-scheduler/action-scheduler.php';   // only for WP-010's Action Scheduler needs

add_action('plugins_loaded', [\Acme\Orders\Kernel::class, 'init']);
register_activation_hook(__FILE__, [\Acme\Orders\Kernel::class, 'activate']);
register_deactivation_hook(__FILE__, [\Acme\Orders\Kernel::class, 'deactivate']);

// uninstall.php
defined('WP_UNINSTALL_PLUGIN') || exit;
require_once __DIR__ . '/vendor/autoload.php';
\Acme\Orders\Kernel::uninstall();
```

### `WpKernel`

`Middag\WordPress\Runtime\WpKernel` is `abstract` and implements the framework's `HostKernelInterface`. It is `@api`, as the framework's port is since 2.0.0-rc.14 (FW-024; WP-006, amendment of 2026-12-07). The lifecycle, by entry of the port, as the framework leaves each choice to the host: `init()` boots once per process and never throws for a plugin kernel (a boot failure is kept and the plugin stays inert); `container()`, `get()` and `dispatch()` before a boot, or after a failed one, throw `KernelBootException`; `handle()` runs only on `admin_init` and `template_redirect` and throws `LogicException` on any other action.

```php
abstract class WpKernel implements HostKernelInterface
{
    // HostKernelInterface: static entries, always called on the plugin's own class.
    final public static function init(): void;
    final public static function handle(): void;
    final public static function container(): ContainerInterface;
    final public static function dispatch(object $event, ?string $eventName = null): object;

    // Adapter entries, same rule.
    final public static function get(string $id): object;
    final public static function swap(string $id, object $instance): void;
    final public static function activate(bool $networkWide = false): void;     // WordPress passes $network_wide
    final public static function deactivate(bool $networkWide = false): void;
    final public static function uninstall(): void;
    final public static function diagnosticChecks(): array;   // list<DiagnosticCheckInterface> the plugin's options imply (WP-010, rule 22); reads no container
    final public static function resetAll(): void;   // tests only

    // What the plugin supplies.
    abstract protected static function plugin(): WpPluginOptions;
    abstract protected static function facadeBase(): string;     // class-string<AbstractFacade>, own facadeSlot()
    abstract protected static function hookFacade(): string;     // class-string<HookFacade>, in the facadeBase slot
    abstract protected static function modelBase(): string;      // class-string<Model>, uses OwnsModelSlot
    abstract protected static function messengerOptions(): MessengerOptions;
    abstract protected static function moduleDirectories(): array;   // list<array{0: string, 1: string, exclude?: list<string>, sourceDirectory?: string}>: root, namespace, discovery options
    abstract protected function wire(): void;
    protected static function schemaClasses(): array { return []; }  // list<class-string>, FW-017 attributes
    protected static function hostEntries(): array { return []; }    // list<string>, the plugin's ids read by id
    protected static function services(ContainerBuilder $builder): void {}   // explicit definitions, after discovery
    protected static function onActivate(): void {}    // container-free, after the schema upgrade on activation, on each site activated
    protected static function onDeactivate(): void {}  // container-free, after the library's deactivation, on each site deactivated
    protected static function onUninstall(): void {}   // container-free, after the library's uninstall cleanup, on each site

    // Used by wire().
    final protected function on(string $hook, Closure $callback, int $priority = 10, int $acceptedArgs = 1): void;
    final protected function shortcode(string $tag, Closure $callback): void;
    final public function component(): HostComponentContextInterface;
}
```

- **One instance per plugin class.** The base keeps its instances in a static map keyed by `static::class` (the class the entry was called on, as `facadeSlot()` is for facades, FW-016), never by a single slot of the base. A static entry called on `WpKernel` itself has no instance and throws `LogicException` naming the plugin kernel class to call. Two plugin kernels never read each other's instance, container, facade slot, Model slot or component context.
- **`init()` is idempotent per plugin.** The first call boots ("Boot sequence" below); every later call returns. It never throws.
- **`handle()`** runs the plugin's entry for the current WordPress action: on `admin_init` the admin early entry, `AdminRouteRegistrar::handleEarlyRequest()`, which acts only on `admin.php` with a `page` slug the plugin registered and does nothing in `admin-post.php`, `admin-ajax.php` or any other script (WP-008 rule 23); on `template_redirect` the front entry, `PublicRouteRegistrar::dispatch()` (WP-007). It is the only front dispatcher: `PublicRouteRegistrar::register()` on `init` adds the rewrite rules and the query variable and hooks nothing on `template_redirect`, so the wiring of the example above runs a matched route once. `AdminRouteRegistrar` is a library host entry, registered with the kernel `http_kernel` and the access gate; the plugin's fallback for an unmatched page is its own `AdminPageFallbackInterface` binding, not a constructor closure. On any other action `handle()` throws `LogicException`. The REST entry is `WpRestKernel`'s route callback (WP-007, WP-008).
- **`container()` and `get()`.** `get()` reads a facade accessor or an id tagged `middag.host_entry`. Any other id throws `ServiceNotFoundException` whose message names the id, the tag and `hostEntries()`, never Symfony's advice to make the service public; a `ServiceNotFoundException` for another id (a missing dependency of a host entry) reaches the caller as Symfony throws it. It never answers `null`, never wraps the exception and has no `has()` beside it. Before a boot, or after a failed one, both throw `KernelBootException`.
- **`dispatch()`** is `EventDispatcherRegistrar::resolve(static::container())->dispatch($event, $eventName)` (FW-007). A listener exception reaches the caller unwrapped.
- **`swap()`** delegates to `middag.facade_swaps` of this plugin's container (FW-022). It refuses an id that is not a facade accessor (`LogicException`) and an instance of another type (`InvalidArgumentException`). A swap in one plugin never reaches another.
- **`on()` and `shortcode()`** call `add_action()` (or `add_shortcode()`) and record the hook. A failure inside `wire()` removes every hook `wire()` added, so nothing is half registered.
- **`activate()`, `deactivate()` and `uninstall()`** are the lifecycle ("Lifecycle" below). `Runtime\PluginLifecycle` is not part of the package: these three entries replace it.
- **Static state of the adapter.** The adapter's own static points are a closed list, each with a reset seam, kept closed by `tests/Architecture/WpStaticSurfaceListTest` in the shape of the framework's list test (FW-016): the instance map `WpKernel::$kernels` (an instance or a remembered boot failure per plugin class), the serving-plugin record `WpKernel::$serving` with its flag `WpKernel::$mainHandled` ("Serving plugin" below), and the once-per-process shutdown-guard flag `WpKernel::$shutdownGuard` (WP-009, rule 16). `WpKernel::resetAll()` clears every point of the list. The record lasts the PHP process, which on WordPress is one request; a long-running runtime that serves several requests from one process calls `resetAll()` between them. No other class of `src/` declares a static property.

`Middag\WordPress\Runtime\WpPluginOptions` (`@api`, `final readonly`) is the one value object that carries the plugin's values to the base kernel, to `WpBootstrap` and to the lifecycle:

```php
public function __construct(
    public string $pluginFile,                // the main file: its header gives the version, its directory the base path
    public string $componentName,             // ^[a-z][a-z0-9_-]{0,39}$
    public string $tablePrefix,               // ^[a-z0-9_]+$, never empty (WP-012)
    public int $schemaVersion = 0,            // 0 means the plugin has no tables
    public WpCapabilityMap $capabilities = new WpCapabilityMap([], []),
    ?string $cacheGroup = null,               // resolved into public string $cacheGroup: the component name with '-' as '_' when null (WP-012)
    ?string $textDomain = null,               // resolved into public string $textDomain: the component name when null (WP-012)
    bool $failureTable = false,               // resolved into public ?string $failureTable: <tablePrefix>messenger_failures when true, null when nothing is async (WP-010)
    public ?Closure $bearerTokenCheck = null, // Closure(): ?int, the user the token of this request authenticated, or null (WP-008 rule 7)
    public ?string $vendorDirectory = null,   // the plugin's own vendor directory; <plugin directory>/vendor when null
    public ?string $containerDirectory = null,
);
public function versionOption(): string;      // <tablePrefix>schema_version
```

The constructor validates each value against its pattern and throws `InvalidArgumentException`: the plugin file is a `.php` path; the component name and the text domain match `^[a-z][a-z0-9_-]{0,39}$`; the table prefix and the cache group match `^[a-z0-9_]+$`, so the prefix is never empty; with a failure table, the prefix starts with a letter and has at most 23 characters, so `<tablePrefix>messenger_failures` matches `^[a-z][a-z0-9_]{0,22}messenger_failures$` and is never a WordPress table, and the schema version is 1 or more; the schema version is 0 or more; a directory is `null` or a non-empty path. `cacheGroup` and `textDomain` are public `string` properties, resolved from their defaults, and `failureTable` a public `?string` one, derived from the prefix. The default capability map is empty and denies every key: it grants nothing, so it is not a default capability (WP-008).

### Boot sequence

`init()` runs these steps in this order, once per plugin and process:

1. **Environment hint.** `Environment::reportHostHint(WpEnvironment::hint())` (FW-022), before any build, on the cold and on the warm path. `WpEnvironment::hint()` (`@internal`) returns `wp_get_environment_type()` unmapped. The framework maps it (`local`, `development` to `dev`; `staging`, `production` to `prod`) after `PHPUNIT_TEST`, `MIDDAG_ENV` and `APP_ENV`. `ServiceDiscovery`, `#[When]` and the dump key all read `Environment::getEnvironment()`. Every plugin reports the same value, because it comes from WordPress.
2. **Library version guard.** `LibraryVersionGuard::check($componentName, $vendorDirectory)` and the registration of `WpLibraryVersionNotice::render()` ("Library versions across plugins"), before the container, with the fallback logger. The guard reads only `installed.php`, so a mismatch that breaks the compile in step 4 is still reported by name.
3. **Schema upgrade and requirements.** When `schemaVersion` is above 0, `WpSchemaUpgrader::forPlugin(static::plugin(), static::schemaClasses())` runs if `isBehind()` (WP-012); it reads no request input. Then `ActionSchedulerRequirement` is checked when the plugin needs it (WP-010 rule 30), before any hook is added.
4. **Container.** The component context (`WpComponentContext`, built from `WpPluginOptions`), then the warm path (`WpContainerCache::load()`) or the cold build ("Build order"). The synthetic id `WpKernel::class` is set to the instance on both paths, and the plugin's `bearerTokenCheck` is bound to `WpBearerTokenCheck`, read from `WpPluginOptions` at run time and never compiled into the dump (WP-008 rule 7).
5. **Plugin slots.** The facade slot is bound with `facadeBase()::setFacadeContainer($container)`. The Model slot is set on `modelBase()`: `setConnection()`, `setCastResolver()` and `setEventDispatcher()` (FW-013, FW-016). A slot that already holds another container, connection or dispatcher is replaced with a warning, never an exception (FW-016, FW-022).
6. **Modules and hook classes.** `WpModules` (`@internal`, tagged `middag.host_entry`) runs each module's `register()` then `boot()` in dependency order, through the framework's `ModuleLoader` over the rows of `moduleDirectories()` (FW-012): every `register()` first, with the plugin's container, then every `boot()`. The modules are the concrete `AbstractModule` classes that discovery found under the rows, listed by class name; build step 5 hands them to the loader, which orders them, leaves out a module that is not enabled and writes the enabled classes in dependency order to the parameter `middag.modules`, the list `WpModules` reads on the cold and on the warm path. A dependency cycle or a missing dependency (refused by the loader at build step 5, and again by `WpModules`), or a module whose `register()` or `boot()` throws, is a boot failure. Then `WpHookRegisters` (`@internal`, tagged `middag.host_entry`, built with `#[AutowireIterator('middag.hook_register')]`) calls `register(HookManagerInterface $hooks)` of every `HookRegisterInterface` service the discovery found, with the plugin's hook manager, except the classes any discovered module lists in its `HOOKS` constant, enabled or not (build step 5 writes every discovered module class to the parameter `middag.modules.discovered`): an enabled module's own `boot()` registers those, so each hook class registers once, and the hook classes of a module the loader left out (not enabled, or depending on a module that is not) never register.
7. **Library hooks.** `WpMessengerHooks::register()` (WP-010) first, so a missing Action Scheduler fails the boot before any hook of this step, then `WpSessionHooks::register()` (WP-013) and the session sweep hook, each read through `get()`.
8. **Entries.** `wire()`.

**Hook snapshot.** Before step 5 the base records, through `WpHookSnapshot` (`@internal`), the set of `(hook name, priority, callback id)` of every callback in `$wp_filter`, the id being WordPress's own `_wp_filter_build_unique_id()` (`wp-includes/plugin.php:1000`), and the map of `$shortcode_tags` from tag to callable. A copy of the `$wp_filter` array would not do: it shares the `WP_Hook` objects, and the difference would be empty. Every hook or shortcode that steps 5 to 8 add, through the library's `HookSupport`, a plugin hook class or a module calling `add_action()`, `add_filter()` or `add_shortcode()` directly, or `wire()`, is therefore known to the boundary below.

**Failure.** A `Throwable` from any step is a boot failure. `init()` catches it, wraps it in `Middag\WordPress\Exception\KernelBootException` (`@api`, extends `RuntimeException`, carries the cause and the plugin kernel class), and then:

- keeps no half-built kernel: every `(hook name, priority, callback id)` added since the snapshot whose callable is defined in a file under the plugin's directory or under the library's directory is removed with `remove_filter()` at its priority. A shortcode tag added since whose callable is defined there is removed with `remove_shortcode()` (`wp-includes/shortcodes.php:101`); a tag that existed in the snapshot and was overwritten is restored to its previous callable with `add_shortcode()`.
  - **The file of a callable** is resolved by its shape: `ReflectionFunction` for a closure and for a function name string; `ReflectionMethod` for an array `[object or class, method]`, a `'Class::method'` string and an invokable object (its `__invoke`), with the file of the method's declaring class. When `getFileName()` returns false (an internal function or method) the callable stays and its path never goes through `realpath()`.
  - **The comparison** runs `realpath()` on both sides and checks that the file starts with the directory followed by `DIRECTORY_SEPARATOR`. The plugin's directory is its plugin directory. The library's directory is the `src/` directory its classes were actually loaded from, found by reflection on a library class (`WpKernel`), whatever vendor directory that copy lives in. This covers the session hooks, the hook classes', the modules' and `wire()`'s. A callback of another plugin that the boot made run (a filter of `get_option()`, an action a module fired) and that registered a hook of its own is never removed. Then the base unbinds the facade slot and the Model slot it bound (`setFacadeContainer(null)`, `Model::resetSlot()` on `modelBase()`), and the failure is remembered in the instance map for the rest of the process, so no later call boots again. The plugin is inert even when the failure comes after the hooks of steps 6 and 7;
- writes one `critical` line through the framework's `ErrorLogFallbackLogger` (FW-015), built without the container, with the plugin, the exception class and the message, once per process;
- registers `WpBootFailureNotice` (`@internal`) on `admin_notices` (`network_admin_notices` on a network). It prints only when `current_user_can('activate_plugins')` (`manage_network_plugins` on a network), with fixed, escaped text that names the plugin and says the plugin is inactive until the error log entry is resolved. It shows no exception message and no file path;
- registers on the plugin's messenger hook (`<component>_messenger_envelope`, WP-010) one callback, built without the container: on Action Scheduler it rethrows the remembered `KernelBootException`, so the action is marked failed with the boot cause (FW-008, the second rethrow case); on the WP-Cron fallback it schedules the same argument again with `redelivery + 1` and returns, because WP-Cron removed the event before it ran (WP-010 rule 12);
- returns. The plugin is inert: no route, menu, shortcode or hook defined in its own files or the library's runs; an internal callable it registered, whose file cannot be known, stays. Every other plugin and the site keep running.

The exceptions that reach this boundary are named: a facade class on the default slot or on another slot than the plugin's (`LogicException`), a compile failure (a missing port or a non-public route without a capability, `AccessConfigurationPass` and `WpAccessPass`, WP-008; a missing failure transport, a `scheduler.task` tag or a recurring declaration WordPress cannot express, `WpMessengerPass`, WP-010; a parameter outside the dump's closed list), a module's `register()` or `boot()`, a missing Action Scheduler (`ActionSchedulerRequirement`, WP-010), and a failure in `wire()`. `registerRoute()` on `rest_api_init` checks the same ports again and throws only for a container that did not pass the compile (WP-008 rule 19).

What each kind of callback does after a failed boot:

| Kind | After a failed boot | Why |
|---|---|---|
| Entry hooks (`init`, `rest_api_init`, `admin_menu`, `admin_init`, `template_redirect`), user callbacks and system hooks of `wire()` | removed | The page of every other plugin keeps working. |
| Hooks of the plugin's hook classes and of its modules (step 6) | removed | They would read services through `Kernel::get()`, which throws. |
| Session hooks (`wp_login`, `set_logged_in_cookie`, `wp_logout`) and the session sweep (step 7) | removed | Login and logout of the site keep working. |
| The messenger task hook | Action Scheduler: rethrows the remembered `KernelBootException`; WP-Cron: schedules the message again | The message stays in the host queue; WP-010 reconciles it on the next good boot. |
| `uninstall()` | runs the container-free cleanup, then logs the boot failure and returns without the plugin's `PluginUninstallInterface` entry | The plugin can still be deleted from the admin screen (Deliberate exceptions). |
| `activate()`, `deactivate()` | run: they never boot | Plain objects only (Lifecycle). |
| Any other failure of a callback after a good boot | propagates | Only a boot failure is handled this way. |

### Lifecycle

- **`activate()` never boots.** `plugins_loaded` has already fired in the activation request, and WordPress includes the plugin file after it (`plugin_sandbox_scrape()`, `wp-admin/includes/plugin.php:673`; `activate_{plugin}`, `:703`), so an action added then never runs. `activate()` builds plain objects only: it runs `WpSchemaUpgrader::forPlugin()` when behind (which creates the failure table too, WP-010), deletes the recurring state option so the next reconcile writes the plan, and deletes the rewrite fingerprint option so the next `init` flushes the plugin's rewrite rules (WP-008 rule 21). Then it runs the plugin's static `onActivate()` (for example, granting the plugin's capabilities to roles), which reads no container either and may use the schema. Last, it schedules again the WP-Cron messages `deactivate()` parked (`WpRedelivery::unpark()`, WP-010 rule 12) and schedules the session sweep. When `onActivate()` throws, WordPress leaves the plugin inactive with the schema tables and version only, and no event of the plugin scheduled; nothing is undone, because on a reactivation those tables hold the site's data. The next activation runs again from the start: the schema step skips a site that is not behind, the failure table is ensured, and each step is idempotent. The uninstall removes what the aborted activation left.
- **`deactivate()`** clears the session sweep, parks the pending WP-Cron messenger events (`WpRedelivery::park()`, WP-010 rule 12), calls `WpRecurringScheduler::clear()` (WP-010), clears the dump (`WpContainerCache::clear()`, through the checked directory of control d, and nothing when the directory is refused), deletes the rewrite fingerprint and the `rewrite_rules` option, so WordPress rebuilds its rules without the plugin's on the next request (`WP_Rewrite::wp_rewrite_rules()`, `wp-includes/class-wp-rewrite.php:1493`-`:1497`). It reads no container.
- **`uninstall()`**: when the plugin lists a `Runtime\Contract\PluginUninstallInterface` entry (`@api`, `uninstall(): void`) in `hostEntries()`, read statically with no boot, it first boots and runs that entry, for the work that needs the plugin's services. When the boot fails, or the entry throws, it logs the failure through the framework's `ErrorLogFallbackLogger` and goes on. Then, always and in this order, it runs the cleanup that needs no container (`WpMessengerUninstaller::uninstall()` (WP-010), the recurring and rewrite options and the dump directory through `WpContainerCache::remove()`, through the checked directory of control d, and nothing when the directory is refused), the plugin's static `onUninstall()` (for example, removing the plugin's capabilities from roles or purging its data), and the clearing of the session sweep. A plugin with no entry never boots on uninstall. The boot of an entry runs the schema step and schedules the sweep; the cleanup that follows it removes what it wrote, so a purge in `onUninstall()` is never undone and WordPress still deletes the plugin's files.
- **Multisite.** The lifecycle acts on every site the plugin is on, through `NetworkSupport` (`@internal`), which lists the sites with `get_sites(['fields' => 'ids', 'number' => 0])` (every site, not the default page of 100) and runs each step between `switch_to_blog()` and `restore_current_blog()`, also when the step throws:
  - `activate(bool $networkWide = false)` and `deactivate(bool $networkWide = false)` take the `$network_wide` WordPress passes to the activation and deactivation hooks. A network activation runs the whole activation (schema and failure table, recurring state, parked messages, session sweep, `onActivate()`) on every site; a network deactivation runs the whole deactivation and `onDeactivate()` on every site of the network, except a site that also activated the plugin by itself (`active_plugins`), where WordPress keeps it active, so it keeps its queue, its schedule and its sweep. When a step throws, the switch back to the original site still happens and the exception reaches WordPress; the sites before it are done. A site activation or deactivation on a network, and every call on a single site, act on the current site.
  - `uninstall()` boots and runs the plugin's `PluginUninstallInterface` entry once, on the site that runs `uninstall.php`, then runs the container-free cleanup, `onUninstall()` and the clearing of the session sweep on every site of every network, in the order of the single site. A plugin's `onUninstall()` therefore covers one site and never loops over the network itself.
  - The kernel adds three network hooks in `init()`, before the boot's hook snapshot and without the container, so a failed boot keeps them, and only on multisite: on `wp_initialize_site` at priority 100, after WordPress created the new site's tables, a site created while the plugin is active on the network (`active_sitewide_plugins`) is activated; on `wp_uninitialize_site` at priority 5, before WordPress drops the site's tables, the container-free cleanup runs on the site; on `wpmu_drop_tables`, the plugin's schema tables join the site's tables WordPress drops. WordPress deletes the site's uploads directory, the dump and the protected store with it.
  - Activation and deactivation act on every site of the current network (`network_id`); the uninstall acts on every site of every network, because the plugin's files are shared by all of them.
  - Action Scheduler creates its tables on a site the first time it runs there. The messenger's cancel (`ActionSchedulerSupport::unscheduleAll()`) queries nothing on a site of a network without them, which has no action to cancel.
  - The uninstall drops the failure table and keeps the schema version, with the plugin's data, unless `onUninstall()` purges them. The activation therefore creates the failure table when it is missing, whatever the version (`WpSchemaUpgrader::ensureFailureTable()`), so a reinstall that is not behind gets it back.
  - Limits of the host. A network activation, deactivation or uninstall runs every site in one request: on a large network (`wp_is_large_network()`) it may run out of time. A step that stops part-way leaves the sites it reached done and the rest not; WordPress marks the plugin network-active only after the activation hook returns, so the activation is run again, and each site's step is idempotent (the schema step skips a site that is not behind). A plugin active on one site of a network is not loaded when the network admin deletes that site, so its tables stay; a network-active plugin is always loaded.

### Build order

The cold build runs these steps in this order. WP-007 and the other records refer to this list:

1. the definition of `WpKernel::class`, the only synthetic id, tagged `middag.host_entry`;
2. `(new WpBootstrap($component, static::plugin()))->configure($builder)`;
3. `MessengerDefinitions::register($builder)` and `MessengerConfigurator::configure($builder, static::messengerOptions())`;
4. `ServiceDiscovery::register($builder, $root, $namespace, $exclude, $sourceDirectory)` over each row of `moduleDirectories()`. A row may carry `exclude` (globs relative to the source directory; `ServiceDiscovery::DEFAULT_EXCLUDE` when absent) and `sourceDirectory` (`src` when absent). Discovery throws `LogicException` when the root has no such directory (FW-022), and loads `config/services.php` of a root when it exists. It returns the facade classes it found;
5. the module loader: `ModuleLoader` over the concrete `AbstractModule` classes step 4 discovered, each extension, then its `build()` (FW-012, FW-022); it writes the enabled classes in dependency order to `middag.modules`, and the adapter writes every discovered module class to `middag.modules.discovered`, both parameters of the dump's closed list, for boot step 6. Then the adapter removes each discovered definition a module left out owns, and each alias to it, as the framework's standalone runtime does: a class belongs to the module with the deepest namespace that contains it, so a module that is not enabled, or depends on one that is not, brings no service, hook class, route or listener to the compile, and a class of it that needs a service only its extension defines does not fail the build. A namespace that a left-out module shares with an enabled one keeps its classes, which cannot be told apart, except the hook classes the left-out module lists in `HOOKS`; a hook class an enabled module lists is never removed. A plugin gives each module a namespace of its own when a module that is off must take its other services with it;
6. `static::services($builder)`, the plugin's explicit definitions, after discovery so they win;
7. `FrameworkDefaults::register($builder)`, each binding guarded so every binding above wins; it returns the framework facades;
8. `middag.host_entry` on each id of `hostEntries()`; `WpBootstrap::configure()` has tagged the library's;
9. the facade check: `WpFacadeLoader` ("Facades") checks every facade class;
10. `KernelPasses::register($builder, $facades)` last before the compile: the framework passes, the HTTP kernel services (`HttpKernelFactory::register()` is called there), the hook locator and the event dispatcher (FW-007, FW-022); then `WpAccessCheck::publish($builder)` tags the access gate, the access listener, `http_kernel` and `event_dispatcher` `middag.host_entry`;
11. compile;
12. `WpAccessCheck::verify($builder)` on the compiled container (WP-008, rule 3), after every compiler pass: the access gate and its ports, the access listener on `event_dispatcher`, which receives no call but `addListener` and `addSubscriber` in any letter case, each with its arguments a positional list, the constructor arguments of the gate, the listener and `http_kernel` a positional list too, the dispatcher and `http_kernel` exactly Symfony's and wired to each other with `HttpKernelInterface` an alias of `http_kernel`, no plugin listener in the reserved range of `kernel.controller`, and the admin entry (`verifyAdminEntry()`): `AdminRouteRegistrar` public, built exactly as its class with no factory and no configurator, its `$kernel` argument the reference `http_kernel` and its `$gate` argument the reference `middag.access_gate`, read by position under the same list-shape rule; a failure fails the boot and nothing is dumped;
13. dump (`WpContainerCache::write()`), then `prune()` of every other key.

The check of step 12 trusts plugin code and guards the access wiring against misconfiguration and accidental third-party passes, not against a hostile plugin, which can bypass the gate in plain PHP anyway (WP-008, rule 3, "Threat model"). Its `Middag\Framework\` class-prefix exemption in the reserved range of `kernel.controller` mirrors the framework's `ReservedListenerPriorityPass`. `AdminRouteRegistrar` is registered by the library with its kernel argument set to the reference `http_kernel` and its gate argument to the access gate, and step 12 verifies both arguments too.

A warm boot runs none of them and never calls `WpBootstrap::configure()`; the dump it loads was written only after step 12 passed. The cold and the warm container resolve the same services, and a test proves it.

### Facades

- The library ships no facade base and no concrete facade: a library base would put every plugin in one slot.
- Boot step 5 binds the plugin's facade slot (`facadeBase()::setFacadeContainer()`) and sets its Model slot, then the hook classes run. A failed boot unbinds both, and `WpKernel::resetAll()` unbinds the slots of every booted plugin.
- `WpBootstrap::configure()` binds `HookManagerInterface` to the framework's `HookManager`: the plugin's hook facade is over it, and `FrameworkDefaults::register()` returns the framework's `HookFacade` once it is bound.
- `Middag\WordPress\Runtime\WpFacadeLoader` (`final readonly`, implements `FacadeLoaderInterface`, `@api`; `__construct(string $pluginKernel, string $facadeBase, string $hookFacade, array $facades)`, `getDefinitions(): array`, which returns each class once keyed by its short name, `array<string, class-string<FacadeInterface>>` as the framework port states from rc.12, and refuses two distinct classes with one short name; the short name and the class are read through reflection, so a class-string with a leading backslash or in another letter case names the same class and is no collision) reads, with `AbstractFacade::slotOf()` (FW-022), the slot of every facade class that reaches `KernelPasses::register()`: the discovered ones, the plugin's `hookFacade()` and the facades of `FrameworkDefaults::register()`. A class on the default slot (`AbstractFacade::class`), `HookFacade` without a subclass included, is refused with `LogicException` that names the plugin kernel class and the facade class, before anything is bound, and so is a class on any slot other than the slot of the plugin's facade base (`slotOf($facade) !== slotOf($facadeBase)`): a facade copied from another plugin, or extending another plugin's base, would resolve from that plugin's container, a read across plugins. That is a configuration error found at the first cold boot.
- **An occupied slot is a different case.** When the plugin's own slot already holds another container (a test that rebuilds the kernel, a second boot of the same plugin after `resetAll()`), the framework clears it, rebinds it and logs a warning in both containers' loggers; it never throws (FW-022).
- `Kernel::swap()` asks the container's `FacadeSwapRegistry` (which refuses a non-accessor with `LogicException` and a wrong type with `InvalidArgumentException`) and drops the plugin's cached facade root of that accessor. `PluginFacade::swap()` and `Kernel::swap()` rebind every later resolution of the accessor in that plugin: the facade root, `Kernel::get()` and an action argument. They do not reach an object built before the swap or a consumer wired by another id of the same service (FW-022).

### Inertia, the Model slot and the session bags

- **Inertia has one writer.** `WpBootstrap::configure()` registers the framework's `InertiaRequestListener` on the plugin's kernel with the plugin's `InertiaConfiguration` value object (bundle path or version, URL generator, HTML bootstrap, the mount id derived from the component name) and the adapter's shared props. The plugin configures it the Symfony way: it overrides the `InertiaConfiguration` definition in `services()`, and that explicit definition wins over the bootstrap default. It runs on `kernel.request` at priority 384, on the main request only, which on WordPress is the serving plugin's (WP-007). It resets the three Inertia classes, flushes the shared props, binds the kernel's `request_stack` and writes everything again. It keeps the request it wrote for in a field of its own kernel, compared by identity, never in a request attribute and never read through `InertiaFactory::currentRequest()` (FW-016). The framework's `FlashShareListener` and `CsrfTokenShareListener` share after it. The page is built on `kernel.view` (priority 8) by `InertiaRequestListener::onView()` of the plugin's own kernel, from the event's request. No code of the library or of the plugin calls an `InertiaAdapter`, `InertiaFactory`, `InertiaVersionManager` or `InertiaManager` method at boot, in a host callback, in a task or in a sub-request, and no configurator of `request_stack` binds the stack when the service is built.
- **Serving plugin.** The plugin entry on WordPress is the handler the plugin registered and WordPress dispatches for this request, never the order in which kernels boot or run. Three handlers qualify:
  - an admin page: `admin.php` with a `page` slug the plugin registered (`AdminRouteRegistrar`), known on `admin_init`. Two plugins that register the same page slug are an invalid configuration: WordPress keeps one menu entry for the slug, both entries see the request, the first claim serves it, and the other plugin's handling is a sub-request whose answer is not the page WordPress shows. A plugin derives its page slugs from its own component name (`<component>-<page>`), as `AdminRouteRegistrar` does, so two plugins never share one;
  - a public front route: on `template_redirect`, after `WP::parse_request()` (`wp-includes/class-wp.php:262`), the matched rewrite rule is one of the plugin's and `$wp->matched_query` carries the plugin's query variable, so two plugins with the same regex have one serving plugin, the one WordPress's single stored rule points to;
  - the outermost REST route: in a request WordPress serves as REST (`wp_is_serving_rest_request()`), the request of the first `rest_pre_dispatch` whose route is the served one, the `rest_route` query variable without its trailing slash (`/` when empty), as `rest_api_loaded()` passes it to `serve_request()`, and whose method is the served one, the request line's method replaced by `$_GET['_method']` or else the `X-HTTP-Method-Override` header, as `serve_request()` sets it (`WpRequestFactory::servedRestRoute()`, `@internal`), when that route is one of the plugin's. A `rest_do_request()` made before the served dispatch (on `rest_api_init`, `rest_authentication_errors` or a CORS filter) has another route or method: it is a sub-request, and the served dispatch that follows is still the outermost. `WpRestKernel` records that request on `rest_pre_dispatch` at the lowest priority and compares the request a route callback gets with it by identity. A counter of `rest_pre_dispatch` and `rest_post_dispatch` does not work: WordPress applies `rest_post_dispatch` in `serve_request()` outside `dispatch()` and not after a nested `rest_do_request()`, and it applies both to each batch item. A batch item (a request of its own inside the `/batch/v1` dispatch), a nested `rest_do_request()` and a dispatch from a page that is not a REST request are not outermost.
  The decision is recorded in `WpKernel::$serving` (the component) when the handler is reached, never earlier, and does not change for the rest of the request: the first claim of the process (`WpKernel::claimMainRequest()`, `@internal`, with the flag `WpKernel::$mainHandled`) gets the main request, and every later claim, by another plugin or by the same handling again, gets a sub-request. Before it is known (every callback on `plugins_loaded`, `init`, `wp_loaded` or `parse_request` on a front request) there is no serving plugin and every handling is a sub-request. Only the serving plugin's entry handles the request as `HttpKernelInterface::MAIN_REQUEST`. Every other handling (another plugin called inside that page, a shortcode, a block, a hook or callback, a batch item, a nested `rest_do_request()`) passes `HttpKernelInterface::SUB_REQUEST` with the plugin's own session, so its main-request-only listeners (Inertia, flash, CSRF token) write nothing. `onView()` throws a `LogicException` that names the route, before it reads the shared props, for any request the listener did not record: a sub-request, a guest plugin inside a served request, a duplicated request. A guest plugin therefore cannot render a page into another plugin's response (FW-016). A response of a request with no serving plugin is marked `private` when it used the session or took a verifier token (WP-013).
- **The Model slot is the plugin's.** Every model of the plugin extends `PluginModel`; no class of the plugin extends `Model` directly. The base kernel sets the connection, the cast resolver and the event dispatcher on `modelBase()` at boot (step 5). The connection is a lazy `ConnectionResolverInterface` (`WpModelConnectionResolver`, `@internal`) that reads `ConnectionAdapterInterface` from the plugin's container on the first model query, so a boot that runs no model never reads `$wpdb`. A plugin's model never reads another plugin's connection or dispatcher.
- **Session bags are per plugin.** `WpBootstrap::configure()` builds the attribute and flash bags with the storage keys `_middag_<component>_attributes` and `_middag_<component>_flashes` (FW-021, WP-013).
- `HostContext` is never read or written by the library or by a plugin.

### `WpBootstrap`

`Middag\WordPress\Runtime\WpBootstrap` is `@api` and `final`. It implements the framework's `BootstrapInterface` (class A, FW-024) and has no static member:

```php
final class WpBootstrap implements BootstrapInterface
{
    public function __construct(HostComponentContextInterface $component, WpPluginOptions $options);
    public function configure(ContainerBuilder $builder): void;
    public function platform(): string;            // 'wordpress'
    public function getProjectRoot(): string;      // the plugin directory
    /** @return array{componentName: string, tablePrefix: string, cacheGroup: string, textDomain: string, failureTable: ?string, debug: bool} read at call time, never compiled into a definition */
    public function getOptions(): array;
}
```

- **The kit compiles.** `WpBootstrapConformanceTest` extends `BootstrapConformanceTestCase` (FW-024) with `new WpBootstrap($component, new WpPluginOptions(pluginFile: <fixture>, componentName: 'fixture', tablePrefix: 'fixture_'))`. `configure()` on a fresh builder with `KernelPasses::register()` compiles: every port is bound, the capability map is the empty one of `WpPluginOptions` and denies every key, and the fixture declares no route.
- **Ports.** `configure()` sets the parameter `kernel.debug` to `WpDebug::fromConstants()->enabled` (WP-009) and binds, by interface id, one WordPress implementation for each port the host answers:

  | Port | Class | Specified in |
  |---|---|---|
  | `AuthenticatorInterface` | `WpAuthenticator` (`bearerTokenCheck`) | WP-008 |
  | `CapabilityCheckerInterface` | `WpCapabilityChecker` over the `WpCapabilityMap` of the options | WP-008 |
  | `CsrfTokenVerifierInterface` | `WpNonceVerifier` | WP-004 |
  | `HostSessionStorage`, the `Session` service with plugin bag keys | `WpSessionStorage`, `HostSession` | WP-013 |
  | `HostEventBridgeInterface` | `WpHostEventBridge`, prefix `<component name>/` | this record |
  | `ComponentNameResolverInterface` | `WpComponentNameResolver` over the plugin's `HostComponentContextInterface`, so the native component is the plugin slug | WP-006 |
  | `ConfigResolverInterface`, `UserContextResolverInterface`, `MaintenanceGateInterface`, `HookfileLoaderInterface` | `WpConfigResolver`, `WpUserContext`, `WpMaintenanceGate`, `WpHookfileLoader` | WP-006 |
  | `ConnectionAdapterInterface`, `SqlDialectInterface`, `VersionTrackerInterface`, `FilesystemInterface` | `WpdbConnectionAdapter`, `WpdbSqlDialect` over `WpTableNames(tablePrefix)`, `VersionTracker(versionOption())`, `WpUploadsFilesystem(componentName)`, so two plugins never share an uploads directory | WP-006, WP-012 |
  | `cache.app`; `TranslatorInterface` with its probe; HTTP client; mail transport | `WpObjectCacheAdapter(cacheGroup)`; `WpTranslator(textDomain)`; `GuardedHttpClient` behind `WpSiteProxyHttpClient` by `WpHttpClientFactory::create()`; `WpMailTransport` | WP-012 |
  | `ResponseEmitterInterface`; `ExceptionRendererInterface` and the logger chain | `WpResponseEmitter`; `WpExceptionRenderer`, `WpErrorLogLogger` | WP-007, WP-009 |
  | the two transport factories, `WpMessengerPass`, the user-context middleware | WP-010 classes | WP-010 |
  | `LibraryVersionNoticeInterface` | `WpLibraryVersionNotice` | this record |
  | `InertiaRequestListener` with the plugin's configuration | the framework class | this record, FW-016 |

- **`\wpdb` is a runtime factory.** `configure()` registers the id `wpdb` with the factory `[WpGlobals::class, 'wpdb']` (`@internal`, returns the `$wpdb` global), so `WpTableNames`, `WpDbDeltaSchemaBuilderAdapter` and `WpFailureTransport` receive it by autowiring and the dump holds the call, never a handle. There is no `wordpress.*` synthetic service.
- **Every binding is private.** `configure()` tags with `middag.host_entry` the library ids that WordPress code or the base kernel reads by id: `AccessGate`, `AccessRequirementReader`, `WpCallbackGate`, `WpRestKernel`, `RestRouteRegistrar`, `RestRouteAttributeRegistrar`, `AdminRouteRegistrar`, `WpBearerTokenCheck`, `PublicRouteRegistrar`, `WpRouter`, `WpRouteAccessReport`, `CronRegistrar`, `WpSessionHooks`, `WpSessionGarbageCollector`, `WpMessengerHooks`, `WpModules`, `WpHookRegisters`, `LibraryVersionGuard`, `ConnectionAdapterInterface`, `event_dispatcher`, `CommandSerializer`, `messenger.bus.default` and `MessengerConsole`. Each id is tagged by the area that binds its class, once; `WpBootstrapTest::theLibraryHostEntriesAreTaggedOnce` asserts the set bound so far. The framework's logger default keeps the tag it carries (FW-022). The plugin tags only its own ids (step 9).
- **The dump holds no site value and no secret.** No binding reads a WordPress global, option or constant into a definition argument. Values WordPress decides at run time (`WP_DEBUG_DISPLAY`, the proxy settings, `https_ssl_verify`, `$wpdb`) are read by factories at call time. `WpDumpParametersPass` (`@internal`) fails the compile, naming the parameter, when a container parameter outside a closed list holds a value: `kernel.debug` and the framework's own parameter names, the module loader's `middag.modules` and the adapter's `middag.modules.discovered` (class names) among them. A plugin reads its configuration at run time through `ConfigResolverInterface`.

### Private by default, host entries

- Every discovered service, every framework default and every WordPress binding is private. The framework's `HostVisibilityPass` is the only code that makes a service public: the facade accessor ids and every definition tagged `middag.host_entry` (FW-022). The library ships no visibility pass.
- A callback that needs a service not tagged is a wiring error that surfaces as `ServiceNotFoundException` at the first call.
- Controllers become public through Symfony's `RegisterControllerArgumentLocatorsPass`. No resolver reads a controller or a middleware from the container by id.

### Locators replace the ten `has()` lookups

No class of the library types a PSR-11 `ContainerInterface` for a lookup. Each of the ten becomes constructor injection, a Symfony `ServiceLocator` built from a tag, or a host entry read through `Kernel::get()`.

| Lookup | Replacement |
|---|---|
| `Kernel.php:289` (`HookRegistrar`) | `WpHookRegisters` over the `middag.hook_register` tag (boot step 6) |
| `Kernel.php:297` (`CronRegistrar`) | a host entry read in a `wire()` hook; a missing definition throws `ServiceNotFoundException` |
| `Kernel.php:307` (`RestRouteRegistrar`) | the same, on `rest_api_init` (WP-008) |
| `LogSupport.php:54`, `:61` | `LogSupport::resolve()` does not exist. Classes that log take `Psr\Log\LoggerInterface` by constructor |
| `WpRestKernel.php:233` | route middleware comes from `middag.route_middleware_locator` (FW-022); `WpRestKernel` has no middleware chain (FW-001) |
| `ControllerResolver.php:37` | `LocatorControllerResolver` and `middag.controller_locator` (FW-001, FW-022). A controller not in the locator is an error, and nothing builds a class name with `new` |
| `RequirementResolver.php:55` | capability definitions are an `#[AutowireLocator]` over `CapabilityDefinitionInterface` services; a definition the locator does not hold is unknown and denied (FW-020) |
| `HookRegistrar.php:93` | `HookRegistrar` does not exist |
| `CronHandler.php:44` | `CronHandler` does not exist (WP-010) |

A `has()` swapped for a `try`/`catch` around `get()` is the same fail-open and is not an accepted form of any row.

### Events and hooks

- `KernelPasses::register()` calls the framework's `EventDispatcherRegistrar::register()` (FW-007). Each container has its own `event_dispatcher`, so two plugins' dispatchers never meet. Typed events use `#[AsEventListener]` and `EventSubscriberInterface` on discovered services.
- `Middag\WordPress\Hook\HookRegistrar` and `Middag\WordPress\Hook\Contract\HookInterface` do not exist, with no alias. A class that registers WordPress actions and filters implements `Middag\Framework\Kernel\Contract\HookRegisterInterface` (`public function register(HookManagerInterface $hooks): void`, an instance method since framework rc.11), is discovered, tagged `middag.hook_register` by autoconfiguration, and registered by `WpHookRegisters` at boot step 6. A class outside the discovered resources is not registered, and no file name decides.
- `HookRegisterInterface::register()` is an instance method: a hook class is a private service, takes its collaborators by constructor injection and receives the plugin's `HookManagerInterface`. Its WordPress hooks still go through `HookSupport`. A callback that returns domain data or changes state from request input is a user callback (WP-008).
- `HookSupport` stays `@internal`: it is the library's one seam over `add_action()`, `add_filter()`, `do_action()` and `apply_filters()`, and no other class of `src/` calls those functions. A plugin writes `add_action()` in its own hook classes or uses `on()` in `wire()`.
- `WpHostEventBridge` stays `@api` and implements `HostEventBridgeInterface` with native WordPress actions (WP-003). Its constructor is `__construct(string $hookPrefix)` with no default, and `WpBootstrap::configure()` binds it with `<component name>/`.
- `PluginHookFacade` is over `HookManagerInterface`, the framework's per-instance string-hook registry (FW-007), separate from the dispatcher and from native `add_action()`.
- The authenticator is not replaceable: `WpAuthenticator` is the only `AuthenticatorInterface` binding, and a token plugin enters through `determine_current_user` (WP-008 rule 7). There is no `RequestAuthenticatorInterface`.

### Compiled container and its dump

`Middag\WordPress\Runtime\WpContainerCache` is `@api` and `final readonly`:

```php
final readonly class WpContainerCache
{
    /** $key is keyFor() of the six values; $debug turns resource tracking on. */
    public function __construct(HostComponentContextInterface $component, ?string $directory, string $key, bool $debug);
    /** The first 16 hex characters of an HMAC-SHA-256 under wp_salt('auth') over the six values. */
    public static function keyFor(string $componentName, string $pluginVersion, string $environment, bool $debug, string $basePath, string $libraryFingerprint): string;
    public static function defaultDirectory(string $pluginSlug): ?string;   // <uploads basedir>/middaglib-cache/<slug>/container, null when not usable
    public function className(): string;           // the class the dump declares: the component and the key
    public function path(): ?string;               // the dump file of this key, null without a directory
    public function load(): ?ContainerInterface;   // includes the fresh dump and returns the instance it returns, or null
    public function write(string $php, array $resources): void;   // ABSPATH guard, a closing return of the instance, then ConfigCache::write(); atomic
    public function ensureDirectory(): bool;       // false when no usable directory exists
    public function prune(): void;                 // removes the files of every other key of this component
    public function clear(): void;                 // removes every dump file of this component, keeps the directory, the deny files and other plugins' dumps
    public function remove(): void;                // removes this component's dumps, then the directory when no other dump file remains
}
```

Two more public members are `@internal` and are not part of the `@api` signature: `refusesDump(): bool`, which the kernel reads to compile in memory when `load()` refuses a dump for its owner or its mode, and the static `withProbe(...)`, which takes the four constructor arguments and a `WpDumpDirectoryProbe` (`@internal`) that answers for the process user, the owner of a path and the temporary directories, for tests only.

- **Writing.** The cold build compiles once and dumps with `PhpDumper` (`class` is `className()`) through `ConfigCache`, which writes a temporary file and renames it, so a concurrent request never reads a half-written file (FW-012). `write()` puts the guard after the opening tag and ends the file with `return new \<class>();`, so `load()` takes the instance from the `include` and never builds a class from a variable name. The cold request serves the compiled builder; the next request includes the dump. A dump that fails (a definition `PhpDumper` cannot express, a full disk) logs one `warning` and leaves the compiled container serving the request, as without a directory. A class of one key already declared in the process cannot be declared again, so `load()` returns null for it and the kernel compiles; only a test boots one plugin twice in a process.
- **Location.** The default is `<uploads basedir>/middaglib-cache/<plugin-slug>/container` (`wp_upload_dir(null, false)`), the directory WordPress itself needs writable, as FW-012 names it. It is never inside the plugin directory, which every update replaces. A host that disables PHP execution in uploads still works: the dump is included by PHP, never requested over HTTP. On multisite each site's uploads directory holds its own copy of the same dump. The plugin slug is the plugin directory name, lowercased, with any character outside `[a-z0-9_-]` replaced. `defaultDirectory()` returns null when the uploads base directory is missing, not writable, reported with an `error`, or resolves inside `WP_PLUGIN_DIR`, `WPMU_PLUGIN_DIR` or a system temporary directory (`sys_get_temp_dir()`, `/tmp`, `/var/tmp`, `/dev/shm`). The constant the plugin passes as `containerDirectory` overrides the default and is the recommended setting where a directory above the document root exists; `ensureDirectory()` holds it to the same rules as the default: it refuses one inside the plugin directory, a plugins directory or a system temporary directory, and control d applies to it.
- **No writable directory.** The kernel compiles in memory on every request and does not dump. It logs one `warning` per process, after a good boot (the boot runs once), and registers `WpContainerCacheNotice` (`@internal`): an escaped administrator notice (`activate_plugins`, `manage_network_plugins` on a network) that names the plugin and `WpPluginOptions::$containerDirectory`, the setting the plugin exposes as a constant, with no file path. The plugin runs, slower; it never falls back to the system temporary directory.
- **Security.** Five controls, each with a test:
  - **a. The file starts with `defined('ABSPATH') || exit;`**, written by `write()` right after the opening tag, so a direct request executes nothing.
  - **b. Deny files.** `ensureDirectory()` writes an empty `index.php`, an `.htaccess` that denies all access (`Require all denied`, with `Deny from all` under `IfModule` for Apache 2.2) and a `web.config` that denies requests for IIS; both also send `X-Content-Type-Options: nosniff` and `Content-Disposition: attachment` (the `.htaccess` under `IfModule mod_headers.c`). An existing deny file is kept. They cover every file in the directory, the `.meta` and `.meta.json` files that `ConfigCache` writes with debug on included. Nginx ignores both, so the consumer documentation lists the `location` block that returns 403 for the directory.
  - **c. The dump holds no secret** (`WpDumpParametersPass`, above). Reading it exposes the service graph and the plugin's file paths, and no credential.
  - **d. Modes, links and owner.** Directories are created `0750` and files written `0640`. `ensureDirectory()`, `load()`, `prune()`, `clear()` and `remove()` refuse a directory that is a symbolic link, that the group can write or others can read, write or enter (`fileperms() & 0027`, sticky bit or not; only those permission bits are judged, not the setuid, setgid and sticky bits, so a setgid `02750` directory, common under a group-shared uploads tree, is accepted), that sits under an ancestor others can write without the sticky bit (`& 0002` without `& 01000`: another local user could rename the directory away and put their own in its place) or under an ancestor, up to the filesystem root, owned by a user other than the process user and root (the same rename, by that ancestor's owner; checked with the owner rule below, so skipped where the posix functions do not exist, and an ancestor not created yet or whose owner cannot be read is not judged by its owner), that sits under a system temporary directory, or that is not owned by the effective user of the PHP process (`fileowner()` against `posix_geteuid()`; skipped where the posix functions do not exist, refused when the owner cannot be read). The temporary-directory and ancestor rules run on the configured path as written and on its `realpath()`, so a symbolic link in the configured path (under `/tmp`, or inside an open ancestor where another user can swap it) is refused even when its target is safe; `load()` and `write()` then use the resolved path that was checked, never the configured one, so a link swapped after the check changes nothing. `load()` also refuses a dump file, or a `.meta` or `.meta.json` file beside it, that is a symbolic link (a dangling one included), and one of those files (with debug on `ConfigCache` unserializes `.meta` and writes `.meta.json` next to it, so a metadata file another user placed or can change refuses the dump) that the group or others can write (`& 0022`) or that is not owned by the effective user of the PHP process (with the owner rule above: skipped without the posix functions, refused when the owner cannot be read); such a file is neither included nor written over. A refusal counts as "no writable directory": the kernel compiles in memory, with the `warning` and the administrator notice. `clear()` and `remove()` (on `deactivate()` and `uninstall()`) and `prune()` act through the checked directory only and do nothing when it is refused. They list the checked directory with `scandir()` and match each file name in PHP, never with `glob()`: `glob()` reads the whole path as a pattern, so a directory named `site[1]` would match its neighbour `site1` and clear that directory's dumps outside the one checked.
  - **Why the group is judged on the dump directory only.** The group of an ancestor is not judged: on many WordPress hosts `wp-content` and the uploads tree are writable by a deploy or web-server group (`0775`, often setgid), the same group that can write the plugin directories and so already runs code in the site; refusing such an ancestor would push those sites to compile on every request for no boundary gained. The dump directory itself is the adapter's own, created `0750`, so any wider bit on it is a change made after the fact and is refused. A standard install (`uploads` at `0755`) and a group-writable `wp-content` both keep the dump. A configured path with a `..` segment is refused before any directory is created, because `mkdir()` would create the directories before the `..` wherever they are. The boundary is other local users and processes; plugin code is trusted.
  - **e. An unguessable name.** The key is keyed by `wp_salt('auth')` (`wp-includes/pluggable.php:2579`), a secret of the site that is never written into the dump, so a party that can write to the directory cannot compute which file the next request includes.
- **Key.** The file name and the dumped class name carry the six values of `keyFor()`: the component name; the plugin version read from the plugin header on disk (`get_file_data()`, `wp-includes/functions.php:6908`; one read of the header per request, an accepted cost); `Environment::getEnvironment()`; the debug flag (`WP_DEBUG === true`); the real path of the plugin directory, so a deploy that switches a symbolic link or a cloned site compiles again; and the library fingerprint: the real directories of the loaded copies of `Middag\WordPress\Runtime\WpKernel` and of the framework's `ContainerFactory`, plus the `version` and `reference` that the plugin's set (`<WpPluginOptions::$vendorDirectory>/composer/installed.php`, the set the version guard compares) records for every `middag-io/*` package and for `symfony/dependency-injection` (`WpLibraryFingerprint`, `@internal`; no other package counts). The six values are JSON-encoded before the HMAC, so no two value lists share an input. A dump compiled against one copy, or against an older version updated in place, is never run on another. When the plugin's set cannot be read, the fingerprint cannot be computed: the kernel does not dump and compiles in memory, as without a writable directory. The component name is in the key because two plugins in one request each include their dump, and two classes with one name in one process is a fatal error.
- **Freshness.** With debug on, the cache tracks the resources of the build. With it off, the dump is trusted until it is cleared or the key changes.
- **Clearing.** The file and class name is `MiddagWpContainer_<component>_<tag>_<key>`, the component name as a class-name part and `<tag>` the first 8 hex characters of its SHA-256, and a plugin matches its own files on the whole name: two plugins that resolve to one directory, `shop` and `shop_pro`, or `shop-pro` and `shop_pro`, which share a class-name part, never prune, clear or remove each other's dumps. A file of the name before the tag (`MiddagWpContainer_<component part>_<key>`) is matched only by `prune()` of the plugin's own cold build, on the whole component part, so the first cold build after the update removes it; `clear()` and `remove()` never touch one, and while it is in the directory `remove()` keeps the directory as it would for another plugin's dump. When the component part itself ends in `_<8 hex>`, no old name is matched at all: `<part>_<key>` would then also read as the current name of another component (`<other part>_<tag>_<key>`), so a plugin named after another plugin's tag can never prune that plugin's live dump. Two plugins whose names share one class-name part (`shop-pro` and `shop_pro`) cannot tell their old-name files apart, and each one's cold build prunes them: no plugin that has updated includes an old-name file, and one that has not yet updated compiles once and writes it again. Every cold build prunes every other key of the component, so a change of version, environment, debug flag, path or library copy leaves no old file after the next request. `deactivate()` calls `clear()` and `uninstall()` calls `remove()`, which keeps the directory and its deny files while another plugin's dump is in it. A site owner can delete the directory at any time.
- **Cluster.** A node with a local directory compiles its own dump. Nodes that share it are safe because the write is atomic.
- **Shared with the protected store.** Controls b and d, and the place rules, are one `@internal` class, `WpPrivateDirectory`, which the protected store of WP-006 row 8 (`WpPrivateFilesystem`, under `<uploads basedir>/middaglib-private/<plugin slug>-<segment>`) applies too.

### Two plugins in one request

Each plugin has its own plugin kernel class, instance, container, `WpComponentContext`, facade slot, Model slot, event dispatcher, routes, REST namespace, menu slugs, query variable, nonce actions, text domain, cache group, hook prefix, session records and bag keys, messenger hooks and dump file. The library derives each from the component name and holds none in shared state. What the plugins share, on purpose: the WordPress login and session token, the `wp_rest` nonce, `$wpdb`, the environment hint, the process-wide settings of PHP and Symfony that the adapter writes with the same value for every plugin (FW-016), and the Inertia configuration, which only the serving plugin writes. MDL-026 is the Moodle side of the same rule.

The tests run in three places: `tests/Runtime/TwoPluginsOneRequestTest` with two fixture plugin kernels in one PHP process; `tests/Integration/Runtime/TwoPluginsOneRequestTest`, which serves two fixture plugin kernels over real HTTP on one real WordPress and proves the session side (records, anonymous cookies and flash; WP-013), because only real user meta, transients and cookies prove it; and `tests/Integration/TwoPluginsOneSiteTest` on a real WordPress with two fixture plugins active. The demo's WordPress shell repeats the last end to end.

### Library versions across plugins

Every framework-based plugin on a site uses the same version of the middag-io libraries, and the framework's guard compares the Composer metadata of every registered vendor directory (FW-016). This record adds the WordPress end:

- **The guard runs at boot** (step 2): `LibraryVersionGuard::check($componentName, $vendorDirectory)`, where `$vendorDirectory` is `WpPluginOptions::$vendorDirectory`, the plugin's own `vendor/` by default; a site that installs the plugin with a site-wide Composer passes that `vendor/`. It never throws, and the plugin keeps running on the loaded classes.
- **What it compares** (FW-016). The middag-io packages by normalized version, and a development version (`dev-*`, or a normalized version ending in `-dev`) by `reference`; any difference is an `error`. It reads the `installed.php` of each registered Composer loader (an `is_file()` check and an `include` in a `try`/`catch` that validates the shape; an entry without `version` is skipped; a path whose `realpath()` is false matches nothing) and compares only sets that contain a `middag-io/*` package. It leaves out `symfony/polyfill-*`, `symfony/*-contracts` and every entry marked `dev_requirement`. A host vendor directory (the WP-CLI phar) has no `middag-io/*` package and is outside the comparison in 2.0.0, listed in the adapter's support matrix. The result is `unverifiable` alone only when nothing comparable was found. A set that cannot be read and whose directory holds `middag-io/` (`is_dir('<dir>/middag-io')`) adds an `unverifiable` result beside the real mismatches; an unreadable set without it is ignored, so it never hides a real difference between two plugins.
- **`Middag\WordPress\Runtime\WpLibraryVersionNotice`** (`final`, `@internal`) implements `LibraryVersionNoticeInterface`. The base kernel builds it with `new` and the fallback logger at boot step 2, before the container, and `WpBootstrap::configure()` also binds it (as `LibraryVersionNoticeInterface`) with a `LibraryVersionGuard` over the fallback logger, tagged `middag.host_entry`, so that code inside the container reaches the same channel. After `check()` the kernel calls `reconcile()` with the results, which removes the plugin's stored results that the check no longer returned. When the store fails, `notify()` returns true once per instance and false afterwards. `notify()` stores the result in a site transient (`set_site_transient()`, no expiry) under its fingerprint and returns true only for a fingerprint not stored yet, so the guard logs a standing mismatch once per site. A numbered difference, or two `dev-*` references that differ, is logged at `error` and names the plugin that ships the lower version; an `unverifiable` result is a `warning`. No log line carries an absolute path.
- **The notice.** The base kernel adds `WpLibraryVersionNotice::render()` on `admin_notices` at boot step 2, before the container, so a failed boot still shows it, (`network_admin_notices` on a network). It prints only when `current_user_can('activate_plugins')` (`manage_network_plugins` on a network). It runs a `check()` when it renders, reconciles the store with it and prints the stored results of its own plugin (each plugin registers its own notice, so the screen never repeats a plugin); every active plugin's main file is included by then, so the check sees every plugin. A stored result is removed when a later `check()` of the same plugin no longer returns it, an `unverifiable` one included. The notice names both plugins, the package and both versions as escaped text (`esc_html()`), says that the fixes of the higher version may not be active, shows no file path, and names a copy inside `WP_PLUGIN_DIR` or `WPMU_PLUGIN_DIR` by its plugin folder and calls any other copy "a copy outside the site's plugins". An `unverifiable` result says that the library versions could not be compared and names the plugin.
- Nothing about a mismatch reaches a response for another user: no page prop, no header, no HTML comment, no REST field.
- **Symfony packages.** In the sets it compares, the guard also compares every other `symfony/*` package, by minor version (`X.Y`): a different minor is an `error` and reaches the notice like a library mismatch; a different patch gives no notice and no log line (FW-016).
- **A fork is not compared.** The same numbered version with a different `reference` gives no result, for the middag-io libraries and for `symfony/*` alike (FW-016).

### Callbacks outside the kernel

The closed table of user and system callbacks, `WpCallbackGate` and its signature are WP-008's (rules 24 and 25). This record adds only how the plugin wires them: through `on()` and `shortcode()` in `wire()`, each closure reading its services through `static::get()`. The session hooks of WP-013 and the messenger hooks of WP-010 are registered by the base kernel at boot step 7.

### What this record needs from the framework

Each item is fixed in a framework ADR and is a requirement on the framework build this library depends on:

1. **Static entries per plugin.** `HostKernelInterface` called on a plugin class, with the adapter base keyed by `static::class` (FW-016, FW-024).
2. **One environment hint.** `Environment::reportHostHint(?string $hint): void`, read by `Environment::getEnvironment()` after `PHPUNIT_TEST`, `MIDDAG_ENV` and `APP_ENV` (FW-022).
3. **Per-plugin slots.** `AbstractFacade::slotOf()` and the occupied-slot warning (FW-022); `OwnsModelSlot` for `PluginModel` (FW-016).
4. **The Inertia writer.** `InertiaRequestListener` with `InertiaConfiguration`, priority 384 on `kernel.request` for the main request only, the request it wrote for kept by identity in its kernel, and the page built by `onView()` on `kernel.view` at priority 8 (FW-001, FW-016).
5. **The library version guard.** `LibraryVersionGuard`, `LibraryVersionMismatch`, `LibraryVersionNoticeInterface` (FW-016).
6. **Per-plugin session bag keys** (FW-021).
7. **The failed-boot rethrow case** of the host task (FW-008) and the container-free `ErrorLogFallbackLogger` (FW-015).
8. **Discovery** that requires `src/` under each root and loads `config/services.php` after it (FW-022).
9. **The recurring declaration** exposes `from` and `until` (FW-008); until it does, WP-010 refuses them at compile.
10. **The CSRF verifier's stateless hook**, `AbstractCsrfTokenVerifier::statelessRequestIsValid()`, which the framework calls after its same-origin check when the host session reports no session, so `WpNonceVerifier` answers the stateless case without overriding the `final` `isRequestValid()` (WP-004).
11. **The serving plugin on WordPress** names the three registered handlers of "Serving plugin", the public front route included, and states that before `parse_request` a front request has no serving plugin recorded (FW-016).

## Symfony reference

Versions: 7.4 is `symfony/dependency-injection`, `symfony/http-foundation`, `symfony/http-kernel` and `symfony/filesystem` v7.4.25, `symfony/config` v7.4.24 and `symfony/event-dispatcher-contracts` v3.8.1; 8.1 is the first four at v8.1.13, `symfony/config` v8.1.12 and the contracts v3.8.1. A path with one number is the same line on both.

| Concern | Package and file | 7.4 | 8.1 |
|---|---|---|---|
| Compile once; resource tracking only with a cache | `symfony/dependency-injection ContainerBuilder.php` (`compile()`, `setResourceTracking()`) | `:810`, `:184` | `:808`, `:186` |
| Dump a compiled container; the `class` option | `Dumper/PhpDumper.php` (`dump()`) | `:131`, `:139` | `:133`, `:141` |
| `ConfigCache` is always fresh without debug when the file exists; with debug it checks resources | `symfony/config ConfigCache.php` (`isFresh()`) | `:59` | `:59` |
| The dump is written through `dumpFile()`, a temporary file then a rename | `symfony/config ResourceCheckerConfigCache.php` (`write()`); `symfony/filesystem Filesystem.php` (`dumpFile()`) | `:108`, `:113`; `:673`, `:702` | `:108`, `:113`; `:678`, `:707` |
| The kernel includes the dump and names the class from the environment and the debug flag | 7.4 `symfony/http-kernel Kernel.php`; 8.1 `symfony/dependency-injection Kernel/KernelTrait.php` | `:420`, `:436`, `:391`, `:709` | `:120`, `:134`, `:269`, `:359` |
| Registration of a whole resource; `registerForAutoconfiguration()` | `Loader/FileLoader.php`; `ContainerBuilder.php` | `:120`; `:1469` | `:128`; `:1472` |
| Pass types and priorities; `addPass()` | `Compiler/PassConfig.php` | `:26`, `:28`, `:130` | `:26`, `:28`, `:131` |
| Locators built from a map; `#[AutowireLocator]` | `Compiler/ServiceLocatorTagPass.php`; `Attribute/AutowireLocator.php` | `:112`; `:26` | `:112`; `:26` |
| A factory definition is dumped as a call, not as a value | `Dumper/PhpDumper.php` (`addNewInstance()`) | `:1162` | `:1178` |
| A dumped container: `set()` of a synthetic id | `Container.php` | `:140` | `:141` |
| Controllers tagged `controller.service_arguments` are made public | `symfony/http-kernel DependencyInjection/RegisterControllerArgumentLocatorsPass.php` | `:54`, `:56` | `:54`, `:56` |
| Typed listeners compile to tags | `symfony/event-dispatcher DependencyInjection/RegisterListenersPass.php`; `Attribute/AsEventListener.php` | `:26`; `:20` | `:26`; `:20` |
| `dispatch(object $event, ?string $eventName = null): object` | `symfony/event-dispatcher-contracts EventDispatcherInterface.php` | `:32` | `:32` |

| WordPress host fact (6.9.4) | File | Line |
|---|---|---|
| `plugins_loaded` fires after every active plugin file is included; `pluggable.php` is loaded before it | `wp-settings.php` | `:593`; `:575` |
| `register_activation_hook()`, `register_deactivation_hook()`, `register_uninstall_hook()` | `wp-includes/plugin.php` | `:879`, `:902`, `:933` |
| Activation includes the plugin after `plugins_loaded` and fires `activate_{plugin}` | `wp-admin/includes/plugin.php` | `:673`, `:703` |
| `uninstall_plugin()` runs `uninstall.php` with `WP_UNINSTALL_PLUGIN` defined | `wp-admin/includes/plugin.php` | `:1302`, `:1324` |
| `wp_get_environment_type()` | `wp-includes/load.php` | `:250` |
| `WP_DEBUG` default | `wp-includes/default-constants.php` | `:92`-`:94` |
| `wp_salt()` | `wp-includes/pluggable.php` | `:2579` |
| `get_file_data()` reads the plugin header | `wp-includes/functions.php` | `:6908` |
| Empty `rewrite_rules` are rebuilt on the next read | `wp-includes/class-wp-rewrite.php` | `:1493`-`:1497` |
| `admin_notices`, `network_admin_notices` | `wp-admin/admin-header.php` | `:313`, `:299` |
| `_wp_filter_build_unique_id()`; `remove_shortcode()` | `wp-includes/plugin.php`; `wp-includes/shortcodes.php` | `:1000`; `:101` |

## Deliberate exceptions

- **The adapter keeps static state of its own.** `HostKernelInterface` has static entries, so the base kernel holds the instance map in a static point keyed by plugin class, and the serving-plugin record and the shutdown-guard flag will join it as two more static points when they land. The list is closed and tested, and `resetAll()` clears it.
- **`WpKernel` was `@experimental` up to 2.0.0-rc.7.** It implements `HostKernelInterface`, which the framework kept experimental until its 2.0.0-rc.14; WP-006 rule 3 tied the mark to the framework's, and the amendment of 2026-12-07 moved it to `@api`.
- **`uninstall()` does not stop on a failed boot.** WordPress runs `uninstall.php` before it deletes the files; a throw would keep a broken plugin from being deleted. The container-free cleanup runs, and the plugin's own `PluginUninstallInterface` entry is skipped with a logged failure.
- **A boot failure is caught, not thrown.** `plugins_loaded` runs for every request of the site, and an uncaught exception there takes the whole site down. The failure is logged at `critical`, shown to administrators and leaves the plugin inert; a route of the plugin therefore answers WordPress's own 404, and a task of the plugin rethrows (FW-008).
- **A hook class is a service.** `HookRegisterInterface::register()` takes the plugin's hook manager, so a hook class holds injected state that lives as long as the plugin's container.
- **`wp_rest` is global.** A `wp_rest` nonce for plugin A passes plugin B's REST verifier. The capability check and the route's own gate are per plugin (WP-004).
- **The dump lives under the uploads directory by default.** It is the one directory WordPress needs writable on every host. The `ABSPATH` guard, the deny files, the modes, the secret key and the secret-free content are the compensating controls; nginx needs the documented `location` block or the override constant.
- **Without a writable directory the kernel compiles on every request.** A slower plugin with an administrator notice is preferred to an inert one or to a dump in a directory other tenants can read.
- **A swap does not reach an object built before it, or a consumer wired by another id of the same service** (FW-022).
- **One library version per site, and one Symfony minor, checked rather than isolated** (FW-016). A Symfony patch difference is not reported, and the same numbered version with another reference (a fork) is not compared. Namespace-prefix isolation and a shared runtime plugin are outside 2.0.0.

## Tests that prove it

Test classes live under `tests/` of `middag-io/wordpress`. The tests of a fixture plugin kernel prove the base kernel; the boilerplate ships the same tests for its own kernel.

| Clause | Test | State |
|---|---|---|
| The adapter base kernel keeps one instance per plugin class; a static entry never reads another plugin's kernel; a static entry on the base class throws | tests/Runtime/KernelSlotPerPluginTest::twoPluginKernelsKeepTheirOwnInstance, ::aStaticEntryNeverReadsAnotherPluginsKernel, ::aStaticEntryOnTheBaseClassThrows | coded |
| `WpKernel` implements `HostKernelInterface`, is `@api`, and its members keep their signatures | tests/Runtime/KernelSignatureTest::theBaseImplementsTheStaticContract, ::theMembersKeepTheirSignatures | coded |
| The adapter's static points are the closed list of three, each with its reset | tests/Architecture/WpStaticSurfaceListTest::theStaticPointsAreTheClosedList, ::resetAllClearsEveryPoint | coded |
| `init()` is idempotent; the boot steps run in the documented order; the hint is reported before the build on the cold and on the warm path | tests/Runtime/KernelTest::initIsIdempotent, ::theBootStepsRunInOrder, ::theHintIsReportedBeforeTheBuildOnBothPaths | coded |
| `get()` reads facade accessors and host entries; a private id throws `ServiceNotFoundException` that names the tag; a `ServiceNotFoundException` for another id (a missing dependency of a host entry) reaches the caller as thrown; before a boot or after a failed one it throws `KernelBootException` | tests/Runtime/KernelTest::anAccessorResolves, ::aHostEntryResolves, ::aPrivateServiceThrowsNotFoundAndCitesTheTag, ::aNotFoundExceptionForAnotherIdReachesTheCallerAsThrown, ::getBeforeBootThrowsKernelBootException | coded |
| `swap()` rebinds the facade root, `get()` and an action argument; refuses a non-accessor and a wrong type; an object built before keeps the original | tests/Runtime/KernelSwapTest::aSwapReachesTheFacadeAndKernelGet, ::aSwapReachesAnActionArgument, ::aNonAccessorIsRefused, ::aWrongTypeIsRefused, ::aServiceBuiltBeforeKeepsTheOriginal | coded |
| `dispatch()` has the Symfony signature and wraps nothing | tests/Runtime/KernelDispatchTest::theEventNameDefaultsToTheClass, ::aMissingDispatcherNamesTheRegistrar, ::aListenerExceptionIsNotWrapped | coded |
| `handle()` runs the admin early entry on `admin_init` (nothing outside `admin.php` with a slug of the plugin), the front entry on `template_redirect`, and throws elsewhere | tests/Runtime/KernelFrontEntryTest::handleFollowsTheCurrentAction, tests/Admin/AdminRouteRegistrarEntryTest::theEarlyEntryActsOnlyOnItsOwnAdminPhpPage | coded |
| With the example's entry hooks (`register()` on `init`, `handle()` on `template_redirect`) a matched front route runs once, and `register()` adds no `template_redirect` hook | tests/Runtime/KernelFrontEntryTest::theDocumentedFrontWiringRunsAMatchedRouteOnce, tests/Http/Routing/PublicRouteRegistrarTest::registerAddsOneRuleDerivedFromThePathAndTheRequirements | coded |
| A failure in any boot step is caught: no half-built kernel, the `wire()` hooks removed, one `critical` line per process, no second boot in the process, the site keeps running | tests/Runtime/KernelBootFailureTest::eachStepFailureIsCaught, ::noHalfBuiltKernelRemains, ::wireHooksAreRemoved, ::oneCriticalLinePerProcess, ::aFailedBootIsTriedOncePerProcess, ::aBrokenPluginDoesNotBreakAnotherPluginsPage | coded |
| After a failed boot: every hook added since the snapshot is removed, those of hook classes, modules and session hooks included; the Model and facade slots are unbound; a missing Action Scheduler is found before any hook; login and logout keep working; the messenger hook rethrows on Action Scheduler and reschedules on WP-Cron; `uninstall()` runs the container-free cleanup and returns; `activate()` and `deactivate()` run | tests/Runtime/KernelBootFailureTest::aFailureAfterTheHookClassesLeavesNoHook, ::aDirectAddShortcodeIsRemoved, ::anOverwrittenShortcodeIsRestored, ::eachCallableShapeResolvesItsFile, ::anInternalCallableStays, ::aSiblingDirectoryWithTheSamePrefixIsNotMatched, ::theLibraryDirectoryIsWhereItsClassesLoaded, ::anotherPluginsHookAddedDuringTheBootIsKept, ::theSnapshotIsBySetNotByArrayCopy, ::aMissingActionSchedulerLeavesTheLoginWorking, ::theSlotsAreUnbound, ::theTaskHookRethrowsOnActionScheduler, ::theTaskHookReschedulesOnWpCron, ::uninstallCleansUpWithoutBoot, ::lifecycleRunsWithoutBoot | coded |
| The boot failure notice is shown only to `activate_plugins` users (`manage_network_plugins` on a network), escaped, with no exception message and no absolute path | tests/Runtime/BootFailureNoticeTest::onlyAnAdministratorSeesIt, ::theNoticeCarriesNoAbsolutePath, ::theNoticeShowsNoExceptionMessage | coded |
| `activate()` builds plain objects, never boots, upgrades, schedules the sweep, resets the recurring state and the rewrite fingerprint and schedules the parked messages again; `deactivate()` parks the plugin's WP-Cron messages, clears the sweep, the plugin's recurring hooks and the rewrite rules, and leaves another plugin's | tests/Runtime/FixturePluginLifecycleTest::activationUpgradesAndSchedulesWithoutBooting, ::activationResetsRecurringStateAndRewriteFingerprint, ::deactivationClearsScheduleDumpAndRewriteRules | coded |
| `uninstall()` boots and runs the plugin's `PluginUninstallInterface` entry only when `hostEntries()` lists it, then always runs the container-free cleanup, `onUninstall()` and the clearing of the session sweep; a plugin with no entry never boots; a failed boot or a throwing entry is logged and the cleanup still runs; a purge in `onUninstall()` is not undone (the container-free part: `KernelBootFailureTest::uninstallCleansUpWithoutBoot` and `WpMessengerUninstallerTest`) | tests/Runtime/FixturePluginLifecycleTest::uninstallBootsAndRemovesEverything, ::aPluginWithoutAnEntryNeverBootsOnUninstall, ::aThrowingEntryIsLoggedAndTheCleanupStillRuns, ::aFailedBootIsLoggedAndTheCleanupStillRuns | coded |
| `PluginLifecycle` does not exist | tests/Architecture/NoPluginLifecycleTest::pluginLifecycleDoesNotExist | coded |
| The plugin's static `onActivate()` runs on activation without a boot; its static `onUninstall()` runs on uninstall | tests/Runtime/FixturePluginLifecycleTest::activationRunsThePluginHookWithoutBooting, ::uninstallRunsThePluginHook | coded |
| Multisite, on stubs: a network activation and deactivation act on every site of the current network, listed with `number => 0` and `network_id`, and switch back; a network deactivation leaves a site that activated the plugin by itself; a step that throws still switches back, with the sites before it done; a site activation or deactivation acts on the current site; the uninstall runs the entry once and first, then the cleanup and `onUninstall()` on each site of every network; a single site's uninstall runs once; a site created while the plugin is active on the network is activated, at priority 100, and one created while it is active per site is not; a deleted site loses the adapter's state at priority 5 and the plugin's tables, on the deleted site's prefix, through `wpmu_drop_tables`; a reinstall whose schema version survived gets the failure table; a single site adds no network hook; an activation whose `onActivate()` throws leaves no event and the next one completes | tests/Runtime/MultisiteLifecycleTest::aNetworkActivationActivatesEverySite, ::aSiteActivationOnANetworkActivatesTheCurrentSiteOnly, ::aNetworkDeactivationDeactivatesEverySite, ::aSiteDeactivationOnANetworkDeactivatesTheCurrentSiteOnly, ::theUninstallBootsTheEntryOnceAndCleansEverySite, ::theUninstallOfASingleSiteRunsOnce, ::aSiteCreatedOnTheNetworkIsActivatedWhenThePluginIsActiveThere, ::aSiteCreatedOnTheNetworkIsLeftAloneWhenThePluginIsActivePerSite, ::aDeletedSiteLosesTheAdaptersStateAndThePluginsTables, ::aSingleSiteRegistersNoNetworkHook, ::aReinstallWhoseSchemaVersionSurvivedGetsTheFailureTableBack, ::aNetworkDeactivationKeepsASiteThatActivatedThePluginByItself, ::aStepThatThrowsStillSwitchesBack, ::anActivationThatThrowsLeavesNoEventAndTheNextOneCompletes | coded |
| Multisite, on a real WordPress network: a network activation installs the schema table, the failure table and the session sweep on every site; a site activation installs the current site only; a site created later on the network is installed, and one created while the plugin is active per site is not; a network deactivation clears the sweep on every site except one that activated the plugin by itself; the uninstall cleans every site (failure table, sweep, recurring state, rewrite fingerprint) and queries no missing Action Scheduler table; a reinstall after the uninstall gets the failure table back; a deleted site takes the plugin's tables with it and logs no database error; an activation whose `onActivate()` throws leaves the schema table and no event, and the next one completes | tests/Integration/Multisite/NetworkLifecycleTest::aNetworkActivationInstallsEverySite, ::aSiteActivationInstallsTheCurrentSiteOnly, ::aSiteCreatedLaterOnTheNetworkIsInstalled, ::aSiteCreatedOnTheNetworkIsLeftAloneWhenThePluginIsNotActiveThere, ::aNetworkDeactivationClearsEverySite, ::theUninstallCleansEverySite, ::aReinstallAfterTheUninstallGetsTheFailureTableBack, ::aDeletedSiteTakesThePluginsTablesWithIt, ::aNetworkDeactivationKeepsASiteThatActivatedThePluginByItself, ::anActivationThatThrowsLeavesNoEventAndTheNextOneCompletes | coded |
| `WpPluginOptions` validates its values; the default capability map is empty and denies | tests/Runtime/WpPluginOptionsTest::invalidValuesThrow, ::theDefaultMapDeniesEveryKey | coded |
| The failure table derives from the table prefix as `<tablePrefix>messenger_failures`, so a plugin never names a WordPress table | tests/Runtime/WpPluginOptionsTest::theFailureTableDerivesFromTheTablePrefix, tests/Bus/WpFailureTableTest::aCoreTableNameIsRefused (WP-010) | coded |
| The build order is the documented one; explicit definitions come after discovery and win; `KernelPasses::register()` is last; a root without the configured source directory (`src/` by default) fails; a row's `exclude` and `sourceDirectory` reach discovery | tests/Runtime/Composition/BuildOrderTest::theStepsRunInTheDocumentedOrder, ::explicitDefinitionsWinOverDiscovery, ::kernelPassesRegisterLast, ::aRootWithoutSrcFails, ::anExcludeOfAModuleRowReachesDiscovery, ::aSourceDirectoryOfAModuleRowIsDiscovered | coded |
| A warm boot never calls `configure()` and resolves the same services as the cold build | tests/Runtime/Composition/WarmBootParityTest::aWarmBootNeverCallsConfigure, ::coldAndWarmResolveTheSameServices | coded |
| A facade class on the default slot, `HookFacade` without a subclass included, is refused at the first boot with `LogicException`; an occupied slot is replaced with a warning | tests/Runtime/Facade/FacadeSlotBootTest::aPluginOnTheDefaultFacadeSlotIsRefusedAtBoot, ::aHookFacadeWithoutSubclassIsRefusedAtBoot, ::anOccupiedSlotIsReplacedWithAWarning | coded |
| A facade or hook facade on another slot than the plugin's facade base, another plugin's included, is refused with `LogicException` naming both slots | tests/Runtime/WpFacadeLoaderTest::aFacadeOfAnotherPluginsSlotIsRefusedNamingBothSlots, ::aHookFacadeOfAnotherPluginsSlotIsRefused | coded |
| The boot sets the plugin's Model slot; an occupied Model slot is replaced with a warning | tests/Runtime/ModelSlotBootTest::thePluginModelSlotIsSet, ::anOccupiedModelSlotIsReplacedWithAWarning | coded |
| The serving plugin is the registered handler WordPress dispatches (admin page, matched front route with the plugin's query variable, outermost REST route); nothing is recorded before it is known; only its entry handles a main request; every other handling, batch items and nested REST included, is a sub-request with the plugin's own session; an `InertiaResponse` in a sub-request is refused | tests/Runtime/ServingPluginTest::theAdminPageHandlerServes, ::theFrontRouteServesAfterParseRequest, ::aCallbackBeforeParseRequestDoesNotFixTheServingPlugin, ::twoPluginsWithTheSameRegexHaveOneServingPlugin, ::theOutermostRestRouteServes, ::aBatchItemIsASubRequest, ::anotherPluginInsideThePageIsASubRequestWithItsOwnSession, ::aRequestTheListenerDidNotRecordIsRefusedOnView, ::aDuplicatedRequestIsRefused, ::aGuestPluginWritesNothingIntoTheServingResponse, ::aDispatchBeforeTheOuterOneIsNotTheOutermost, ::aDispatchOfTheServedRouteWithAnotherMethodIsNotTheOutermost, ::theServedMethodHonoursTheOverridesOfServeRequest; over real HTTP, tests/Integration/Http/ServingPluginOverHttpTest::theOutermostRouteOfThePluginServesTheRequest, ::aDispatchBeforeTheServedOneDoesNotTakeItsPlace, ::aNestedRestDoRequestIsASubRequestThatNeverServes, ::aPluginNestedInAnotherPluginsRouteArmsNoTerminate (two REST plugins on one site) | coded |
| The Inertia listener is registered with the plugin's configuration, writes on the main request only, and no library code writes Inertia state elsewhere | tests/Http/Inertia/WpInertiaListenerWiringTest::theListenerCarriesThePluginConfiguration, ::aSubRequestWritesNothing, tests/Architecture/NoInertiaWriteOutsideTheListenerTest::noOtherCallerWritesInertiaState | coded |
| The compiled container of a plugin registers the framework's Inertia request listener with the plugin's configuration and subscribes it to `kernel.request`: the framework's rc.12 rule that a composition without Inertia registers no listener applies to the standalone composition only, so an Inertia response of a WordPress action is rendered, never refused by `ControllerResultListener` | tests/Runtime/Composition/HostBindingsCompositionTest::theInertiaListenerIsRegisteredWithThePluginConfigurationAndSubscribed | coded |
| `services()` override: the plugin configures Inertia the Symfony way, by overriding the `InertiaConfiguration` definition in `services()`; its definition wins over the bootstrap default | tests/Runtime/Composition/InertiaConfigurationOverrideTest::aServicesOverrideOfTheInertiaConfigurationWinsOverTheBootstrapDefault | coded |
| `WpBootstrap` binds `HostComponentContextInterface` to `WpComponentContext` built from the plugin's component name and the directory of its plugin file: WordPress is the host, the plugin is the component | tests/Runtime/WpBootstrapTest::bindsTheHostComponentContextFromTheComponentNameAndThePluginFile | coded |
| Module boot: `WpModules` runs every `register()` then every `boot()` in dependency order, from the list build step 5 wrote, which the dump carries; a module's hook class registers once, and the hook class of a module left out (disabled, or depending on a disabled one) never registers, on the cold and the warm path; build step 5 removes the discovered definitions a module left out owns, so a class of it that needs a service only its extension defines does not fail the boot; a dependency cycle, a missing dependency or a module that throws fails the boot through the failed-boot boundary, its hooks removed; the discovered modules are sorted by class name, the hook classes a discovered module that is not enabled lists are skipped, and a hook class an enabled module lists is never removed by build step 5 | tests/Runtime/WpModulesTest::registerThenBootInDependencyOrder, ::theEnabledOrderIsWhatTheDumpCarries, ::aModuleHookClassRegistersOnce, ::theHooksOfAModuleLeftOutNeverRegister, ::aDisabledModuleWhoseHookNeedsItsExtensionStillBoots, ::theClassesOfADisabledModuleNamespaceStayOutOfTheCompile, ::aModuleOwnsTheDeepestNamespaceAndASharedOneOnlyKeepsItsListedHooksOut, ::aDependencyCycleFailsTheBoot, ::aMissingDependencyFailsTheBoot, ::aFailingModuleFailsTheBootAndLeavesNoHook, ::theHooksOfADiscoveredModuleThatIsNotEnabledAreSkipped, ::theDiscoveredModulesAreSortedByClassName, ::aHookAnEnabledModuleListsIsNeverRemoved | coded |
| Hook classes: `WpHookRegisters` registers every discovered `HookRegisterInterface` class; a class outside the discovered resources is not registered | tests/Hook/HookDiscoveryTest::everyDiscoveredHookClassIsRegistered, ::aClassOutsideTheDiscoveredResourcesIsNotRegistered | coded |
| No hook registrar, no `HookInterface`; `HookSupport` is the only caller of the hook functions in `src/` | tests/Architecture/NoParallelHookContractTest::hookRegistrarAndHookInterfaceDoNotExist, tests/Architecture/HookSupportIsTheOnlyHookCallerTest::noOtherClassCallsAddActionAddFilterDoActionApplyFilters | coded |
| `WpHostEventBridge` sends native prefixed actions with the component prefix | tests/Bus/WpHostEventBridgeTest::dispatchBroadcastsANativePrefixedAction, ::listenersOfTwoComponentsDoNotCross | coded |
| No class of `src/` takes a PSR-11 container for a lookup or builds a controller or a middleware by name | tests/Architecture/NoContainerLookupTest::noClassTypesAPsrContainerForALookup, tests/Architecture/NoFailOpenFallbackTest::noClassBuildsAControllerOrMiddlewareWithNew | coded |
| `WpBootstrap` implements `BootstrapInterface` with no static member, binds every port of the table, tags the library host entries once, and passes the kit | tests/Runtime/WpBootstrapTest::implementsBootstrapInterfaceWithNoStaticMember, ::bindsEveryPort, ::theLibraryHostEntriesAreTaggedOnce, tests/Runtime/WpBootstrapConformanceTest (extends `BootstrapConformanceTestCase`) | coded |
| `\wpdb` is a runtime factory; no `wordpress.*` synthetic service; no definition argument holds a WordPress value; a parameter outside the closed list fails the compile | tests/Runtime/ContainerDumpHoldsNoConfigTest::wpdbIsARuntimeFactory, ::onlyTheKernelIsSynthetic, ::noDefinitionArgumentHoldsAWordPressValue, tests/Runtime/WpDumpParametersPassTest::aParameterOutsideTheListFailsTheCompile | coded |
| Services are private by default; accessors and host entries are public; the library ships no visibility pass | tests/Runtime/HostVisibilityTest::everythingIsPrivateByDefault, ::accessorsAndHostEntriesArePublic, tests/Architecture/NoOwnVisibilityPassTest::theLibraryShipsNoVisibilityPass | coded |
| Dump location: under uploads by default, overridable, never in the plugin or the temporary directory, the override included; a standard uploads tree (`0755`, under a group-writable `wp-content`) keeps the dump; without a writable directory the kernel compiles in memory and shows the notice | tests/Runtime/WpContainerCacheLocationTest::defaultsUnderUploads, ::aStandardUploadsTreeIsAccepted, ::aConstantOverridesTheDirectory, ::neverUnderThePluginOrTemporaryDirectory, ::anOverrideUnderTheTemporaryDirectoryIsRefused, ::noWritableDirectoryCompilesInMemoryWithANotice | coded |
| Dump controls a to e: the `ABSPATH` guard; the three deny files and the documented nginx rule; no secret; modes, no symbolic link and no world-writable directory; a key under the site salt | tests/Runtime/ContainerDumpGuardTest::theFileStartsWithTheAbspathGuard, tests/Runtime/WpContainerCacheDenyFilesTest::ensureDirectoryWritesTheThreeDenyFiles, tests/Docs/ContainerDumpNginxRuleDocumentedTest::theDocumentationListsTheLocationBlock, tests/Runtime/ContainerDumpHoldsNoSecretTest::noWpConfigOrOptionValueIsInTheDump, tests/Runtime/WpContainerCacheModesTest::modesAre0750And0640, ::aSymlinkOrWorldWritableDirectoryIsRefused, tests/Runtime/WpContainerCacheKeyTest::theKeyIsKeyedByTheSiteSalt | coded |
| Control d, ancestors and owner: a directory under an ancestor others can write without the sticky bit is refused and accepted with it; a directory under an ancestor owned by a user other than the process user and root is refused; a configured path with a `..` segment is refused before any directory is created; a directory another user owns, or whose owner cannot be read, is refused, and a dump in it is not loaded; without the posix functions the owner is not checked; a symbolic link in the configured path under a temporary directory or an open ancestor is refused, and one under safe ancestors is followed to the resolved directory, on the warm read path as on the write path; a `..` segment is refused on the warm read path too; a dump directory the group can write or others can access (`& 0027`) is refused, and a setgid `02750` one accepted; a dump file, or its `.meta` or `.meta.json` file, that is a symbolic link, that the group or others can write, or that another user owns, is not loaded nor written over, and the kernel compiles in memory with the warning and the notice; the dump is included through the checked path, not the configured one; the probe is not part of the `@api` constructor | tests/Runtime/WpContainerCacheModesTest::aDirectoryUnderAnAncestorOthersCanWriteIsRefusedUnlessSticky, ::aDirectoryOwnedByAnotherUserIsRefused, ::aSymlinkInTheConfiguredPathIsCheckedOnBothSides, ::aDirectoryUnderAnAncestorAnotherUserOwnsIsRefused, ::aParentSegmentInTheConfiguredPathIsRefusedBeforeAnyDirectoryIsCreated, ::aDirectoryWithAModeBitOutside0750IsRefused, ::aDumpFileTheGroupOrOthersCanWriteIsNotLoaded, ::aDumpFileAnotherUserOwnsIsNotLoaded, ::aMetaJsonFileBesideTheDumpIsHeldToTheSameRules, ::theDumpIsIncludedThroughTheCheckedPath, ::theWarmPathChecksTheConfiguredPathToo, ::aParentSegmentIsRefusedOnTheWarmPath, ::theProbeIsNotPartOfTheApiConstructor | coded |
| The key changes with each of the six values and with nothing else; the environment is `Environment::getEnvironment()`; a cold build prunes the other keys; two plugins in one directory prune, clear and remove only their own dumps, and the directory stays while another plugin's dump is in it; a plugin named after another plugin's tag prunes nothing of it; only the cold build's `prune()` takes a file of the name before the tag; `deactivate()` and `uninstall()` leave a refused directory alone; a directory whose name is a glob pattern (`site[1]`) prunes, clears and removes nothing of the directory the pattern matches (`site1`) | tests/Runtime/WpContainerCacheKeyTest::eachValueChangesTheKey, ::theEnvironmentIsTheFrameworkEnvironment, ::aLibraryCopySwitchChangesTheKey, ::anInPlaceLibraryUpdateChangesTheKey, ::nothingElseChangesTheKey, tests/Runtime/WpContainerCacheClearTest::aColdBuildPrunesTheOtherKeys, ::twoPluginsInOneDirectoryPruneAndClearOnlyTheirOwnDumps, ::uninstallKeepsAnotherPluginsDump, ::aPluginNamedAfterAnotherPluginsTagPrunesNothingOfIt, ::onlyTheColdBuildPrunesAFileOfTheNameBeforeTheTag, ::deactivateAndUninstallLeaveARefusedDirectoryAlone, ::aDirectoryNamedLikeAGlobPatternTouchesNoNeighbourDump | coded |
| The dump is written atomically, refreshes with debug on and is trusted with it off | tests/Runtime/ContainerDumpFreshnessTest::theWriteIsAtomic, ::debugOnRefreshesOnASourceChange, ::debugOffTrustsTheDump | coded |
| Version guard: it runs at boot over the plugin's own vendor; `notify()` stores once per fingerprint; a standing mismatch is logged once per site; a lower version is an error naming the lower plugin; an `unverifiable` result reaches the notice; the plugin keeps running | tests/Runtime/WpLibraryVersionNoticeTest::theGuardRunsBeforeTheContainer, ::anUnreadableMiddagSetAddsUnverifiableBesideMismatches, ::aMismatchThatBreaksTheCompileIsStillReported, ::onlySetsWithAMiddagPackageAreCompared, ::polyfillsContractsAndDevRequirementsAreLeftOut, ::anUnreadableThirdPartySetHidesNothing, ::aSiteWideVendorDirectoryIsAccepted, ::theGuardRunsOverThePluginsOwnVendor, ::theNoticeIsPersistedOnce, ::aStandingMismatchIsLoggedOncePerSite, ::aLowerVersionIsAnErrorNamingTheLowerPlugin, ::anUnverifiableResultReachesTheNotice, ::aSymfonyMinorDifferenceIsAnError, ::aSymfonyPatchDifferenceGivesNoNotice, ::aForkWithTheSameVersionIsNotCompared, ::noReadableSetIsUnverifiable, ::thePluginKeepsRunning, ::aFailingStoreReportsOncePerProcess | coded |
| The version notice: only `activate_plugins` users (`manage_network_plugins` on a network), escaped, no absolute path, removed once solved, nothing in any response for another user | tests/Runtime/WpLibraryVersionNoticeTest::aNonAdministratorNeverSeesTheNotice, ::theNoticeUsesTheNetworkHookOnANetwork, ::theNoticeEscapesPluginAndVersion, ::theNoticeCarriesNoAbsolutePath, ::aSolvedMismatchLeavesTheScreen, ::aCopyInsideThePluginDirectoryIsNamedByItsFolder, ::nothingReachesAnotherUsersResponse | coded |
| Two plugins in one process: each resolves its own instance, container, facade slot, Model slot, swaps, routes, gate and capability map, nonces, session records and bag keys, text domain, cache group, hook prefix, messenger hooks and dump class; the page of the serving plugin keeps its Inertia configuration after the other runs callbacks; a broken plugin leaves the other's page working; the default slots and `HostContext` stay untouched | tests/Runtime/TwoPluginsOneRequestTest::eachPluginResolvesItsOwnContainer, ::facadeSlotsDoNotCrossRead, ::restNamespacesAreDisjoint, ::menuSlugsAndQueryVarsAreDisjoint, ::modelSlotsDoNotCrossRead, ::aSwapInOneIsInvisibleInTheOther, ::eachPluginDecidesWithItsOwnMapAndNonce, ::aWpRestNonceIsAcceptedByBoth, ::eachPluginKeepsItsTextDomainAndCacheGroup, ::hostEventsOfOnePluginAreNotHeardByTheOther, ::eachPluginRunsOnlyItsOwnActions, ::theDumpedClassesDoNotCollide (real dumps of two plugins in their own plugin directories, one dump directory, both warm-booted in one request), ::aBrokenPluginLeavesTheOtherWorking, ::defaultSlotsAndHostContextStayUntouched. `::eachPluginKeepsItsTextDomainAndCacheGroup` is coded with the ports change of WP-012; `::eachPluginRunsOnlyItsOwnActions` is coded with the messaging change of WP-010; tests/Runtime/ServingPluginTest::theServingPageKeepsItsInertiaConfiguration | coded |
| Two plugins in one request on a real WordPress: session records and bag keys, anonymous cookies and flash never mix | tests/Integration/Runtime/TwoPluginsOneRequestTest::sessionsOfTwoPluginsDoNotMix, ::eachPluginHasItsOwnAnonymousCookie, ::flashOfOnePluginIsNotConsumedByTheOther (WP-013) | coded |
| The same on a real WordPress with two fixture plugins active: the front plugin serves its page and the REST plugin its route, each without the other | tests/Integration/TwoPluginsOneSiteTest::bothPluginsServeAPageAndARestRouteInOneSite | coded |

## Consumer impact

- **WordPress plugins built on middag-io/wordpress:**
  - declare `final class Kernel extends WpKernel` with `WpPluginOptions`, the facade, hook facade and Model bases, the messenger options, the module directories and `wire()`; call `Kernel::init` on `plugins_loaded`, `Kernel::activate` and `Kernel::deactivate` as the lifecycle hooks and `Kernel::uninstall()` in `uninstall.php`; move container-free activation, deactivation and uninstall steps to the static `onActivate()`, `onDeactivate()` and `onUninstall()`, which run once per site (no loop over the network in them); register the Composer autoloader in the main file;
  - declare `PluginFacade`, `PluginHookFacade` and `PluginModel` with `OwnsModelSlot`, and let every model extend `PluginModel`;
  - pass the capability map in `WpPluginOptions`, mapping each domain capability to the plugin's own WordPress capability;
  - move hook classes to `HookRegisterInterface`, delete the hook registrar, and inject the services a callback needs through the hook class constructor;
  - list every id a WordPress callback reads by id in `hostEntries()`, and replace every `has()` lookup with injection or a locator;
  - never call an Inertia class at boot, in a callback or in a task;
  - set the container directory constant above the document root where the host allows it, or add the documented nginx rule;
  - keep every middag-io library at the version, and every Symfony package at the minor, of the other plugins on the site.
- **The WordPress boilerplate:** ships the plugin `Kernel`, `PluginFacade`, `PluginHookFacade`, `PluginModel`, the registration of `InertiaRequestListener` through `WpBootstrap`, a main file with the `ABSPATH` guard, an `uninstall.php` of three lines, the nginx rule for the dump directory, and the tests of this record for its own kernel; it shows one user callback through `WpCallbackGate` and one system callback.
- **The demo's WordPress shell:** is a plugin with its own plugin kernel, installed beside a second fixture plugin in one site, and shows both plugins serving a page and a REST route in one request without crossing containers, slots, nonces or sessions.
