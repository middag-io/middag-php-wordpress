# API Stability

This document defines what is public and supported in `middag-io/wordpress`, and
how the public surface may evolve, so consumers — the WordPress plugins built on top of the adapter, and any
proprietary layer above it — can depend on it without guessing.

`middag-io/wordpress` is a **host adapter**: it implements the host-bridge
contracts defined by `middag-io/framework` against WordPress' native APIs
(`$wpdb`, gettext, the options/user/post stores, WP-Cron, the REST API), so
domain code written against the framework contracts runs unchanged on WordPress.
It is Apache-2.0 OSS and imports no proprietary MIDDAG code.

## Stability levels

Every type carries a class-level annotation that states its stability:

| Annotation | Meaning |
|---|---|
| `@api` | **Public, supported surface.** Consumer plugins may call, instantiate, type-hint and catch these, implement an `@api` interface, and extend the named extension points. Changes follow [Versioning from `2.0.0`](#versioning-from-200); [Extending](#extending) says what each use is promised. |
| `@internal` | **Implementation detail.** May change or be removed in any release, including patches. Do not depend on these from outside the package. |

If a type has no annotation, treat it as `@internal`. Every type in `src/`
carries exactly one of the two tags.

There is no experimental tier. Up to 2.0.0-rc.7, `Runtime\WpFacadeLoader`
and `Runtime\WpKernel` carried `@experimental` because the framework ports
they implement did. The framework moved its ports to `@api` in 2.0.0-rc.14,
and the next release of this package ships those two types, with
`Database\WpTransactionManager` and `Runtime\WpComponentNameResolver`, as
`@api` (WP-006, amendment of 2026-12-07).
`tests/Tooling/ExperimentalListTest.php` fails when an `@experimental` tag
appears in `src/`.

The public surface is the set of `@api`-annotated types: the consumer-facing API
of the adapter — the REST controller base and its `Http\Contract\` interfaces,
the `Domain\Post` / `Domain\User` repositories and meta helpers, the
optional `Domain\WooCommerce\WooCommerceAvailability` probe, the
adapter-specific `Exception\*` types, the `Persistence` query builder, the
`Settings` and `Definition` builders, the `Support` façade helpers, the mail
helpers, the cron registrar, the plugin options `Runtime\WpPluginOptions`
with `Security\WpCapabilityMap`, `Exception\KernelBootException`, and
the `Diagnostics` boot report: `BootReport`, `PackageReport`, `PackageProbe`,
`CheckResult`, `CallbackCheck`, `DiagnosticsRegistry`, `DoctorCommand`,
`DoctorCommandRegistrar`, `Contract\DiagnosticCheckInterface` and the
`Enum\CheckStatus` / `Enum\CheckScope` enums.

**Composition-root concretes are public too, when a plugin may name them.**
`Runtime\WpBootstrap` binds the framework contracts, and a plugin that binds one
again, or that builds a piece with no container, names the concrete. Those are
`@api` — `Database\WpdbConnectionAdapter`, `Database\WpdbSqlDialect`,
`Config\WpConfigResolver`, `Bus\WpUserContext`,
`Persistence\Query\WpdbConditionCompiler`, `Translation\WpTranslator`,
`Runtime\WpBootstrap` — alongside the host-context,
event-bridge and component-name seams. Type-hint the **framework** contract in
your own code: the concrete is public because you must *name* it when wiring, not
because you should depend on its shape.
`Privacy\PrivacyRegistrar` and `Settings\SettingsPageRegistrar` are built by
the library in the plugin's container with the callback gate, and read by id.

The concretes a consumer never names stay `@internal` wiring:
`Runtime\WpMaintenanceGate`, the SAPI seam of the emitter
(`Http\Emission\SapiInterface`, `Http\Emission\PhpSapi`), the mail transport
(`Mail\WpMailTransport`), the input time zone (`Http\WpInputTimeZoneProvider`),
the exception renderer (`Http\WpExceptionRenderer`), the options of the HTTP
client (`Http\Client\WpHttpOptions`), the hooks and the sweep of the session, the
factories of the messenger transports, and the scheduler and the uninstaller of
the messenger. A plugin asks for the contract of the framework or of Symfony, and
binds an end of its own over that contract when it wants another.
The diagnostics helpers `Diagnostics\PackageInspector`
and `Diagnostics\BootReportRenderer` are `@internal` too, and so are the
WooCommerce value objects `Domain\WooCommerce\OrderReference` and
`Domain\WooCommerce\ProductReference`.

## Extending

- **Using never breaks in a MINOR.** Calling, instantiating, type-hinting and
  catching an `@api` type keep working across MINOR and PATCH releases.
- **Implementing and extending bind both sides.** For an `@api` interface, or
  an `@api` class that is open to extension, a new method or a new parameter on
  an overridable method (even an optional one) is a **MAJOR** change. A new
  optional parameter is a MINOR change only on a `final` class, its constructor
  included.
- **Extension points carry the full promise.** The classes open to extension
  are the bases extended in production by the WordPress plugins built on the
  adapter, `Http\Controller\AbstractWpController` and
  `Http\Controller\AbstractWpRestController`. Their overridable signatures
  change only in a MAJOR. `Runtime\WpKernel` is extended too, by the plugin's
  `final class Kernel`, and is `@api`: its public and protected members
  change only in a MAJOR, except the ones marked `@internal`, which only the
  library calls (`isUninstalling()` is one).
- **Host wrappers carry the full promise.** An `@api` class that wraps a
  WordPress API is an extension point only where the adapter names it as one,
  and it carries the full `@api` promise. When the host changes that API, a
  MINOR adds the new form and marks the old one `@deprecated`, naming the
  replacement ([Deprecation](#deprecation)); the old form stays until a MAJOR.
  The other `@api` classes of `Support`, `Domain` and `Settings`, the wrappers
  and value objects over a WordPress API, are `final`: call and instantiate
  them; do not extend them.
- **One rare exception.** When the host itself breaks and there is no way to
  keep the old form, the break may ship outside a MAJOR. It is always announced
  in the official documentation, with what to change in the code. The public
  page of the promise is
  [Versioning and compatibility](https://docs.middag.dev/libraries/reference/versioning-and-compatibility/).
- **Parameter names.** Parameter names of `@api` methods are part of the
  contract: callers may pass named arguments, so renaming a parameter is a
  breaking change. The one exception is a parameter its docblock marks as an
  internal test seam (the last three of `Http\Session\WpSessionStorage`'s
  constructor; `$sapi` of `Http\WpResponseEmitter` and `Http\WpRestKernel`;
  `$end` of `Admin\AdminRouteRegistrar` and `Http\Routing\PublicRouteRegistrar`):
  it may change in a MINOR, and a plugin leaves it at its default.

## The plugin kernel and process state

Each plugin declares one `final class Kernel extends \Middag\WordPress\Runtime\WpKernel`
and returns its values from `plugin()` as a `WpPluginOptions`
(WP-011). The main file calls `Kernel::init()` on `plugins_loaded` and registers
`Kernel::activate()` and `Kernel::deactivate()` with
`register_activation_hook()` and `register_deactivation_hook()`;
`uninstall.php` calls `Kernel::uninstall()`. These three entries replace the
old lifecycle registrar. `activate()` never boots: it brings the schema up to
date with `WpSchemaUpgrader::forPlugin()`, deletes the rewrite fingerprint and
runs the plugin's static `onActivate()`. `deactivate()` runs the plugin's
static `onDeactivate()` after its own. `uninstall()` runs the library's
container-free cleanup, then the plugin's static `onUninstall()`. None of these
hooks reads the container.

While a transaction is open, of this plugin or of another one, `uninstall()` is
refused before its first step: nothing is removed on any site, the administrator
reads to try again, and the next deletion runs it whole. From its first step on, a
change of the tables of the plugin is sent with a warning in the log, whatever is
open, because WordPress deletes the plugin after it. Call it from `uninstall.php`:
with `register_uninstall_hook()` WordPress forgets the plugin before the call, so
after a refusal the next deletion does not run it, and the tables stay.

On multisite the lifecycle covers every site the plugin is on (WP-011,
"Multisite"): `activate()` and `deactivate()` take the `$networkWide` that
WordPress passes, and a network activation or deactivation runs on every site
of the current network; the uninstall runs its cleanup and `onUninstall()`
on every site of every network, whose files are shared; a site created while the plugin is active on the network is activated,
and a deleted site loses the adapter's state and the plugin's schema tables.
`Runtime\MultisiteLifecycleTest`, and on a real network
`Integration\Multisite\NetworkLifecycleTest`.

The adapter's process state is a closed list of static properties of
`WpKernel`, cleared by `WpKernel::resetAll()` (tests only). Today it holds one:
the instance map `WpKernel::$kernels`, keyed by the plugin kernel class. The
serving-plugin record and the once-per-process shutdown-guard flag that WP-011
plans join the list when they land. No other class of `src/` declares a static
property or a static variable (`tests/Architecture/WpStaticSurfaceListTest`).
Two plugin kernels in one process never read each other's instance or
container. A static entry called on `WpKernel` itself throws `LogicException`.

### Boot and container

`init()` reports `wp_get_environment_type()` to the framework, unmapped, before
any build, then builds the container in the order of WP-011 ("Build order").
Every service is private: the framework's `HostVisibilityPass` publishes only
the facade accessors and the ids tagged `middag.host_entry`. A plugin lists
the ids its WordPress callbacks read by id in `hostEntries()`; any other id
throws `ServiceNotFoundException` from `Kernel::get()`. `moduleDirectories()`
rows are `[root, namespace]`, with the optional keys `exclude` and
`sourceDirectory` handed to the framework's `ServiceDiscovery`. Every concrete
`AbstractModule` that discovery finds under the rows is a module: the
framework's `ModuleLoader` composes it at build step 5 (its extension, then
its `build()`), and boot step 6 runs every enabled module's `register()`, then
every `boot()`, in dependency order, before the hook classes. A dependency
cycle, a missing dependency or a module that throws is a boot failure.

`Kernel::handle()` is the plugin's entry for the current WordPress action.
On `template_redirect` it calls `PublicRouteRegistrar::dispatch()`; the
registrar is a library host entry, so `Kernel::get(PublicRouteRegistrar::class)`
reads it to add routes and call `register()` on `init`. `register()` adds the
rewrite rules and the query variable and hooks nothing on `template_redirect`:
`handle()` is the only front dispatcher, so a matched route runs once. On
`admin_init` it calls `AdminRouteRegistrar::handleEarlyRequest()`, which acts
only on `admin.php` with a page slug the plugin registered; the registrar is a
library host entry too, registered on `http_kernel` and the kernel's access
gate. On any other action `handle()` throws `LogicException`.

Nothing in the adapter looks a service up with `has()`: controllers come from
the framework's `middag.controller_locator`, route middleware from
`middag.route_middleware_locator`, the `middag.rest_controller` controllers
(the REST controllers of both registrars) from the services with that tag,
capability definitions from the services tagged
`middag.capability_definition`. An id outside its locator is an error,
never a `new`. `\wpdb` is the runtime factory `wpdb`; no `wordpress.*` service
exists, and a container parameter outside the closed list of
`WpDumpParametersPass` fails the compile.

### Container dump

The cold build dumps the compiled container through `Runtime\WpContainerCache`
(`@api`) into `<uploads basedir>/middaglib-cache/<plugin-slug>/container`, or into
the directory the plugin passes as `WpPluginOptions::$containerDirectory`
(set it from a constant, above the document root where one exists). The dump
is never written inside a plugins directory or under a system temporary
directory (`sys_get_temp_dir()`, `/tmp`, `/var/tmp`, `/dev/shm`), the plugin's
override included, and never falls back to one. Without a usable directory, or when the plugin's
`vendor/composer/installed.php` cannot be read, the kernel compiles in memory
on every request, logs one `warning` and shows administrators a notice naming
the setting.

The file name and the dumped class carry a key: an HMAC under the site's
`wp_salt('auth')` over the component name, the plugin version, the framework
environment, the debug flag (`WP_DEBUG === true`), the real plugin directory
and the library fingerprint. Each file starts with
`defined('ABSPATH') || exit;`; the directory is `0750`, files `0640`, and a
directory is refused when it is a symbolic link, the group can write it or
others have any access to it (`& 0027`; the setuid, setgid and sticky bits are
not judged, so a setgid `02750` directory is accepted), is under an ancestor
others can write without the sticky bit, or is owned by another user than the
PHP process (checked where the posix functions exist). A dump file, or its
`.meta` or `.meta.json` file, that is a symbolic link, that the group or others
can write or that another user owns is never included. The place rules apply to the configured path and to the path
it resolves to, and the dump is read, written and cleared through the resolved
path that was checked. The directory holds
an `index.php`, an `.htaccess` and a `web.config` that deny every request.
Nginx reads neither, so add this rule to the site's `server` block:

```nginx
location ~* /wp-content/uploads/middaglib-cache/ {
    deny all;
    return 403;
}
```

On nginx, with the directory inside what the web serves, the Site Health screen
of WordPress has a test with this rule for the directory of the plugin. It asks
the web server nothing, so it stays after the rule is there.

A value that a plugin writes as an argument of a service goes into the dump. A
secret comes from a variable of the environment or from the
`ConfigResolverInterface`, which are read when the service needs them.

`deactivate()` removes the dump files and `uninstall()` the directory; a site
owner can delete the directory at any time.

### Facades, swap and the Model slot

The library ships no facade base and no concrete facade. A plugin declares
`facadeBase()` (an abstract facade with its own `facadeSlot()`), `hookFacade()`
(a `HookFacade` subclass in that slot) and `modelBase()` (a `Model` subclass
that uses `OwnsModelSlot`). `Runtime\WpFacadeLoader` checks every facade class
at the cold build and returns each once, keyed by its short name, the hook
facade included; two facades with one short name are refused, and so is a
facade or hook facade whose slot is not the slot of the plugin's facade base
(a facade of another plugin would read that plugin's container). The boot
binds the plugin's facade slot to its container and sets its Model slot (a lazy
connection from the container, the container as cast resolver, the event
dispatcher); a slot another container holds is replaced with the framework's
warning, never refused. `Kernel::swap($id, $instance)` rebinds every later
resolution of a facade accessor in that plugin (the facade root, `Kernel::get()`,
an action argument, a service built after the swap); an object built before the
swap keeps what it received, a non-accessor id throws `LogicException` and a
wrong type `InvalidArgumentException`. `Kernel::dispatch($event, $eventName)`
has the signature of Symfony's dispatcher and wraps nothing.

The plugin configures Inertia the Symfony way: it overrides the
`InertiaConfiguration` definition in its `services()`, and that definition wins
over the default `WpBootstrap` registers
(`tests/Runtime/Composition/InertiaConfigurationOverrideTest`).

The first page is two elements. The client of Inertia, from its version 3 on,
mounts on the first and reads the page from the second:

```html
<div id="acme-app" class="middag-root" data-middag-scope="acme"></div>
<script type="application/json" data-page="acme-app">{"component":"Orders/List","props":{},"url":"/"}</script>
```

The id is `<component>-app`, so two plugins on one page read each one its own.
The entry file of the plugin gives that id and no page:

```tsx
createInertiaApp({
  id: 'acme-app',
  resolve: (name) => pages[`./pages/${name}.tsx`],
  setup: ({ el, App, props }) => createRoot(el).render(<App {...props} />),
});
```

### Hook classes

A class that adds WordPress actions and filters implements the framework's
`Middag\Framework\Kernel\Contract\HookRegisterInterface`. Discovery makes it a
service, autoconfiguration tags it `middag.hook_register`, and boot step 6
calls its `register(HookManagerInterface $hooks)` with the plugin's hook manager. The adapter's former hook registrar and hook
interface are gone, with no alias. `Support\HookSupport` is the
library's one caller of `add_action()`, `add_filter()`, `do_action()` and
`apply_filters()`, and is `@api`: a plugin may call it, or those functions, in
its own hook classes, or use `on()` in `wire()`.

### Host events

`Bus\WpHostEventBridge` is `@api` and sends the framework's host events as
native WordPress actions, so a theme or a satellite plugin hears them with
`add_action()`. It differs from the Moodle bridge in five ways, on purpose:

- `dispatch()` runs `do_action()` and `listen()` adds an action; there is no
  in-memory manager;
- the payload is spread by position and its keys are dropped, because
  `do_action()` has no named arguments;
- every listener receives the whole payload;
- an action cannot stop propagation or answer the dispatcher;
- the hook prefix is the component's own (`<component>/`), so two plugins in
  one request have two hook namespaces and never hear each other.

`Bus\WpUserContext` returns `?int`: the narrowing the port allows, because a
WordPress user id is always an integer. It returns `null`, whoever WordPress
has authenticated, in the contexts it detects:

- WP-CLI (`WP_CLI`), `--user` included: a command that must act as a user
  dispatches with an explicit `UserContextStamp`;
- a WP-Cron run (`wp_doing_cron()`);
- Action Scheduler's queue runner (`action_scheduler_run_queue`);
- the whole loopback request of Action Scheduler's async runner
  (`admin-ajax.php` with `action=as_async_request_queue_runner`), which
  carries the cookies of whoever triggered it;
- an Action Scheduler action being processed by a runner that extends
  `ActionScheduler_Abstract_QueueRunner`, `wp action-scheduler run` and the
  admin list table included.

Work there runs with no user. Other contexts are not detected. In particular,
another library's loopback that forwards `$_COOKIE`, such as a third-party
`WP_Background_Process` or `WP_Async_Request`, resolves the user who triggered
it: code that dispatches there passes an explicit `UserContextStamp`, `null`
for work with no user.

From framework `2.0.0-rc.19` the bus stamps the dispatching user on send
(FW-008), so a message dispatched in a request runs as the user who asked for
it: `current_user_can()`, the default `post_author` and kses with
`unfiltered_html` follow that user in the handler. The framework's kit runs
twice, with WP-Cron and with WP-CLI as the work no user asked for:
`Conformance\WpUserContextConformanceTest`,
`Conformance\WpUserContextCliConformanceTest`. The stamp travels in the
message headers and counts against the 7680 characters a message may take: at
most 68 for a 19-digit user id
(`Bus\WpActionSchedulerTransportTest::aMessageWithTheUserContextStampIsMeasuredWithIt`).

### One copy of each library per site

The adapter checks the libraries a site loads; it does not isolate them. Two
plugins that carry their own copy of a `middag-io` library, or of
`symfony/dependency-injection`, run in one PHP process and share its class
table: the first copy loaded serves both. The version guard compares each
plugin's own `vendor/` at boot step 2 and reports a different version of a
`middag-io` package, or a different minor of a `symfony/*` package, to
administrators through `Runtime\WpLibraryVersionNotice` (`@internal`). A patch
difference is not reported, and a fork with the same version is not compared.
What stays with the plugin, with no copy shared: the kernel instance, the
container, the facade and Model slots, the swaps, the host events, the dumped
class, the REST namespace, the menu slugs and the query variable. What the
process shares: the library classes themselves, and the `wp_rest` nonce.

### Consumer impact

Table names: logical names only; a physical name is now prefixed again.
`WpTableNames::physical()`, the dialect's `table()`, the connection's record
helpers and the schema adapter always write `$wpdb->prefix`, the plugin prefix
and the name. Before, a name that already began with the site and plugin
prefixes was returned unchanged, so on a site whose prefix is a leading part of
a logical name (`m`, `mid` or `middag_` before `middag_event_delivery`) the table
was the bare logical name. A plugin that passed `$wpdb->prefix . 'x'` passes
`'x'`. A table created under the bare name on such a site has a new physical
name now; the plugin renames it in its own upgrade.

A name that already starts with the full prefix (`$wpdb->prefix` or the
network's `$wpdb->base_prefix`, then a plugin prefix that is not empty) is
still prefixed again, and from 2.0.0 it is reported through
`_doing_it_wrong()`, once per name, with the table it names and the logical
name expected: a defect fix, where the doubled `wp_acme_wp_acme_` table was
silent before. With `WP_DEBUG` on, WordPress shows it as a notice.

Schema runs: `WpDbDeltaSchemaBuilderAdapter` checks every statement of its
`dbDelta()` run. A statement that failed before the last one used to pass
unnoticed, because each query clears the error of the one before; from 2.0.0
the run throws `MiddagPersistenceException` with the first failed statement
and its error, and the schema version does not advance. This is a defect fix:
a schema that failed silently before now fails the install or the upgrade.
A run over an unchanged table no longer sends `ALTER COLUMN ... SET DEFAULT`
for a default the server writes another way (`1.5` for `1.50`), and a
`DOUBLE` default written with an exponent (`1e3`, `1.0E+25`) is no longer
refused as a changed default.

Privacy providers: `PrivacyRegistrar::addProviderFactory(string $key, Closure
$factory)` is new. The factory runs at most once per request, the first time a
`wp_privacy_personal_data_exporters` or `wp_privacy_personal_data_erasers`
filter asks for `$key`, so `register()` can run on every request without
building the provider; the gate applies to it as to any other. When the factory
throws, returns no provider, or a provider whose `key()` is not `$key`, the
failure is logged as `critical` and `$key` gets an exporter and an eraser that
return a `WP_Error`; the other keys and WordPress's own exporters keep working.
A later registration under the same key wins, whichever method added it.
`getRegisteredKeys()` answers without running any factory. Constructor change:
`PrivacyRegistrar::__construct(WpCallbackGate $gate, LoggerInterface $logger)`
takes a new, required `LoggerInterface`. A plugin that reads the registrar from
the container (`Kernel::get(PrivacyRegistrar::class)`) is not affected; a
plugin that builds it with `new` passes a logger.

Text and blob sizes: a column declared `longtext` was created as `TEXT`, which
stops at 64 KB; it is now `LONGTEXT`, and `mediumtext`, `mediumblob` and
`longblob` keep their size too (`longblob` was `TEXT`). An existing table widens
on the plugin's next schema version, with its rows kept; a plugin with such a
column raises `schemaVersion` to get it. On a large table the server copies the
table for that `ALTER`. A declaration smaller than the live column (a `LONGTEXT`
column declared `text`) now fails the upgrade instead of being skipped.

Schema upgrades fail closed: a type or default change of an existing column
throws `MiddagPersistenceException`, naming the column, on every install and
upgrade, before anything is applied, and the schema version stays where it
was. Before, the change threw only when the same upgrade also added a table, a
column or an index; on its own it was skipped in silence and the version
advanced. A default is compared by value for the column's type, so `0` and
`0.00` on a `DECIMAL`, or `2020-01-01` and `2020-01-01 00:00:00` on a
`DATETIME`, are the same. A change of `NULL`/`NOT NULL` is still neither
refused nor applied. A plugin that raised `schemaVersion` over a type or
default change now gets a boot failure until it applies the change in the new
`WpKernel::beforeSchemaUpgrade()` (`@api`), which runs inside the upgrade's
lock before the adapter compares the tables, or reverts the declaration:

```php
protected static function beforeSchemaUpgrade(int $fromVersion, int $toVersion, WpdbConnectionAdapter $connection): void
{
    if ($fromVersion < 3) {
        // Version 3 declares `amount` as DECIMAL(12,2).
        $connection->execute(sprintf("ALTER TABLE `%s` MODIFY `amount` DECIMAL(12,2) NOT NULL DEFAULT '0'", $connection->dialect()->table('orders')));
    }
}
```

The step runs on an upgrade, and on an install only over tables that already
exist (a version option deleted by hand), with `0` as `$fromVersion`; when it
throws, the version stays and the next request runs it again, so it is
idempotent. It runs inside the upgrade's lock, which another request takes
after 120 seconds: keep the step within that window. A default with a quote or
a backslash is now refused when the schema is rendered, because `dbDelta()`
cannot compare it, and a boolean default is written `1` or `0`.
`WpSchemaUpgrader::forPlugin()` and its constructor take the step as a new
optional last parameter.

Update limit: `WpdbConnectionAdapter::supports(Capability::UpdateLimit)` is now
`true`, as MySQL and MariaDB accept `UPDATE ... LIMIT n`. The framework's query
builder then writes the limit of an `update()` (`->limit(1)->update([...])`),
which it ignored before: such a call changed every matching row and now
changes at most the limit. `updateOrInsert()` updates through `limit(1)`, so when
several rows match it now changes one of them, and which one is not specified;
before it changed all of them.

New site on a network: when the activation of a site created while the plugin
is active on the network throws, the exception no longer reaches
`wp_insert_site()`. It is logged as `critical` with the site id, and the network
admin sees a notice naming the site until a later activation completes there
or the site is deleted. A plugin that refuses an environment does so in
`onActivate()`, which runs on this path too, not in a wrapper around
`activate()`, which this path never calls.

Activation order: `onActivate()` now runs after the schema step and before the
adapter schedules anything (the parked messages, the session sweep). When it
throws, WordPress leaves the plugin inactive with its tables and schema version
only; the next activation runs again from the start, idempotently, and the
uninstall removes what was left. A plugin's `onActivate()` sees no session
sweep scheduled yet, and must be idempotent, as the adapter's steps are. A
network activation runs the schema and `onActivate()` on every site before it
schedules anything on any site.

Inertia pages: the routed request of the admin and front entries keeps the
URL the browser requested, query included, as its request URI, so the `url`
of an Inertia page is that URL (`/wp-admin/admin.php?page=acme&route=/tickets/new&step=2`),
not the route path; its path info is still the route path. A plugin that read
`getRequestUri()` of a routed request for the route reads `getPathInfo()`. The
login redirect of a front 401 returns to that URL too.

Capability map: `WpCapabilityChecker` logs a `warning` that names a key the
map does not hold, then denies it, as before.

Action Scheduler: the message of a missing Action Scheduler names both ways a
site gets it (the plugin on the site, or the package from the plugin).

Multisite: `WpKernel::activate(bool $networkWide = false)` and
`WpKernel::deactivate(bool $networkWide = false)` take WordPress's
`$network_wide`, so registering them as the activation and deactivation hooks
stays the same. A network activation now installs every site (schema, failure
table, session sweep, `onActivate()`), and a site created later is installed
when WordPress initializes it; before, only the current site was. A network
deactivation and the uninstall act on every site. `onActivate()`,
`onDeactivate()` (new) and `onUninstall()` run once per site, on the site
switched to: a plugin that looped over the network itself in them, or in a
deactivation wrapper around `deactivate()`, drops the loop and moves its
deactivation work to `onDeactivate()`.

Reinstall: the uninstall drops the failure table and keeps the tables of the
plugin with their schema version, so a reinstall repeats no step of
`beforeSchemaUpgrade()` over the data. When `onUninstall()` drops every table, the
version goes too. The activation now creates the failure table when it is
missing, whatever the version, with the new
`WpSchemaUpgrader::ensureFailureTable()`; before, a reinstall that was not
behind ran without it.

Uninstall: when the plugin lists a
`Runtime\Contract\PluginUninstallInterface` entry in `hostEntries()`,
`Kernel::uninstall()` first boots and runs it, for the uninstall work that
needs the plugin's services; a failed boot or a throwing entry is logged.
Then, always, it runs the container-free cleanup, the plugin's `onUninstall()`
and the clearing of the session sweep, so what the boot wrote is removed and a
purge in `onUninstall()` is never undone. A plugin with no entry never boots
on uninstall, as before.
`Runtime\FixturePluginLifecycleTest::uninstallBootsAndRemovesEverything`,
`::aPluginWithoutAnEntryNeverBootsOnUninstall`.

What a plugin built on this adapter does when it moves to the kernel:

- declare `final class Kernel extends WpKernel` with its `WpPluginOptions`, the
  facade, hook facade and Model bases, the messenger options, the module
  directories and `wire()`; call `Kernel::init` on `plugins_loaded`,
  `Kernel::activate` and `Kernel::deactivate` as the lifecycle hooks and
  `Kernel::uninstall()` in `uninstall.php`; move container-free activation and
  uninstall steps to the static `onActivate()` and `onUninstall()`; register the
  Composer autoloader in the main file;
- declare a plugin facade, hook facade and Model base, with `OwnsModelSlot` on
  the Model base, and let every model extend it;
- pass the capability map in `WpPluginOptions`, mapping each domain capability
  to the plugin's own WordPress capability;
- move hook classes to `HookRegisterInterface`, delete the hook registrar, and
  read services in callbacks through the facade or `Kernel::get()`;
- list every id a WordPress callback reads by id in `hostEntries()`, and replace
  every `has()` lookup with injection or a locator;
- never call an Inertia class at boot, in a callback or in a task;
- set the container directory constant above the document root where the host
  allows it, or add the documented nginx rule;
- keep every `middag-io` library at the version, and every Symfony package at
  the minor, of the other plugins on the site.
- read the routes into `WpRouter` (`Kernel::get(WpRouter::class)`, the router
  whose collection the kernel matches) and the admin entry through
  `Kernel::get(AdminRouteRegistrar::class)`; hook `Kernel::handle()` on
  `admin_init`. `new AdminRouteRegistrar(...)` in the plugin goes: the
  constructor now takes the router, the kernel's URL matcher
  (`middag.url_matcher`), `http_kernel`, the access gate, the access
  requirement reader, the capability map, the exception renderer, the emitter,
  an optional `AdminPageFallbackInterface`, the request factory and a logger.
  The fallback callable becomes an `AdminPageFallbackInterface` service bound
  in `services()`, which returns a `Response` and runs only for a safe request;
  `dispatch()` and `handleInertiaRequest()` are removed;
- replace the WordPress capability of `MenuPage` (`$capability`, default
  `manage_options`) and `SubMenuPage` with a domain key of the capability map
  (`$capabilityKey`, required on `MenuPage`, null on `SubMenuPage` for the main
  page's key); an unmapped key fails the registration. The public `$capability`
  property of both classes is removed, and their constructors no longer take a
  `CapabilityEnumInterface` (a `WpCapability` or `WooCommerceCapability` case)
  or a WordPress capability string: map the WordPress capability to a domain
  key in the `WpCapabilityMap` of `WpPluginOptions` and pass that key. Code
  that read `$page->capability` reads `$page->capabilityKey` and resolves it
  with `WpCapabilityMap::capabilityFor()`;
- read the admin script WordPress is serving through the new
  `AdminSupport::currentScript(): ?string` (`@api`, additive: `$pagenow`, such
  as `admin.php`, or null outside the admin), which the admin entry uses to
  act only on `admin.php`;
- read the plugin slug through the framework `ComponentNameResolverInterface`
  where a custom boot failure policy needs the native component: the container
  binds `Runtime\WpComponentNameResolver` (`@api`, additive), whose
  `nativeComponent()` is the plugin's component name;
- declare every admin route under the route base of the page that serves it:
  a route belongs to the page with the longest route base that owns its path
  (on a segment boundary), and a route outside the requested page's base is
  unreachable through that page (404). A main page on `/` does not reach a
  sub-page's routes. Two pages on the same route base under different keys
  fail the registration.
- expect no redirect of the URL matcher through the admin entry: a route
  declared with a trailing slash, or with `schemes` the admin does not use,
  answered a 301 to a front-end URL (on `http` for an `http`-only route) and
  now answers the 404 of a path that matches nothing. Declare admin routes
  without a trailing slash and without `schemes`. A route condition that
  throws answers that same 404 when it belongs to another page's route; under
  its own page it is still the kernel's 500;
- keep the container directory out of the system temporary directory and owned
  by the user PHP runs as: an override under `sys_get_temp_dir()`, `/tmp`,
  `/var/tmp` or `/dev/shm`, a directory another user owns, or one under an
  ancestor others can write without the sticky bit was accepted before and is
  now refused, so the plugin compiles in memory with the administrator notice.
  The rule reads the configured path as well as the resolved one: a symbolic
  link under a temporary directory or inside such an ancestor is refused even
  when it points to a safe place.
  `WpContainerCache::__construct()` keeps its four arguments; the directory
  probe of tests goes through the `@internal` `WpContainerCache::withProbe()`,
  and `refusesDump()` is `@internal` too;
- create a container directory override `0750` (or narrower): a dump
  directory the group can write, or that others can read or enter, was
  accepted before and is now refused, so the plugin compiles in memory with
  the administrator notice. Only the dump directory itself is held to `0750`;
  a group-writable `wp-content` or an uploads tree at `0755` keeps working;
- expect a dump file that the group or others can write, or that another
  user owns, to be neither included nor written over: the plugin compiles in
  memory with the warning and the administrator notice until the file is
  fixed or removed. `deactivate()` and `uninstall()` clear and remove the dump
  only through a directory that passes the same checks, and leave a refused
  one alone;
- expect the container dump to be refused, too, under an ancestor directory
  (up to the filesystem root) owned by a user other than the one PHP runs as
  and root, and for a configured directory with a `..` segment, which is now
  refused before any directory is created; both compile in memory with the
  administrator notice. The dump file and class name gain a tag of the
  component name (`MiddagWpContainer_<component>_<tag>_<key>`); `prune()`,
  `clear()` and `remove()` now touch only the plugin's own dumps, and
  `remove()` (on `uninstall()`) keeps the directory and its deny files while
  another plugin's dump is in it;
- expect a REST write by an application password, with no login cookie and
  no `X-WP-Nonce`, to be accepted: it was refused with 403
  `csrf_token_mismatch` before, and it now needs no nonce. The same holds for
  a bearer token the plugin's `bearerTokenCheck` confirms. The capability
  and the origin check still apply, and any login cookie of WordPress
  (`LOGGED_IN_COOKIE`, `AUTH_COOKIE` or `SECURE_AUTH_COOKIE`) sent with it
  makes the write need the nonce again, as does a physical `GET` or `HEAD`
  that `?_method=` or `X-HTTP-Method-Override` turns into a write: an API
  client sends the real method;
- expect `WpPluginOptions::$bearerTokenCheck` to reach the authenticator: the
  container used to build `WpAuthenticator` without it. The kernel now hands
  the plugin's closure to the authenticator at run time (the dump holds no
  closure), so the authenticator's stateless verdict (WP-008 rule 7) sees it.
  With the session storage of WP-013 (`WpSessionStorage`) wired as the
  verifier's host session storage, that verdict exempts the request from the
  nonce (WP-004 rule 7): a write by an application password or by a `Bearer`
  token the closure confirms, with no login cookie, needs no `X-WP-Nonce`.
  The capability still applies, a `Sec-Fetch-Site`, `Origin` or `Referer`
  header that names another origin is still refused with 403
  `csrf_token_mismatch`, and a request that also sends a login cookie stays
  cookie-based and needs the nonce. A client that keeps sending the nonce
  keeps working;
- expect every concrete `AbstractModule` under the `moduleDirectories()` rows
  to run: the kernel now composes it through the framework's `ModuleLoader`
  and calls its `register()` and `boot()` at boot step 6, where it was only a
  discovered service before. A module with a dependency cycle or a missing
  dependency, or one that throws, now fails the boot (the plugin is inert, one
  `critical` line, the administrator notice). A hook class a module lists in
  `HOOKS` is registered by that module only, once, and never when the module
  is not enabled or depends on a module that is not: a plugin that turns a
  module off through `isEnabled()` no longer gets its hook classes. The
  discovered services a module left out owns (its namespace and the ones
  below it) are removed before the compile, so a class of it that needs a
  service only its extension defines no longer fails the boot. Enabled code
  that used a service of a module that is off now fails the compile: bind the
  service in `services()` or keep the module enabled. A module that shares its
  namespace with an enabled one keeps its classes, except the hook classes it
  lists in `HOOKS`;
- give every facade and the hook facade the plugin's own slot: a facade
  class that extends another plugin's facade base, or a facade copied from
  another plugin, was accepted at boot and resolved from that plugin's
  container; it now fails the boot with `LogicException`;
- give every attachment of an `Email` a file name of its own: two attachments with one name were sent as one (the second
  replaced the first) and now throw `TransportException` before `wp_mail()`;
- expect `WpdbConnectionAdapter::execute()`, `fetch()` and `fetchAll()` to
  refuse, with `WordPressDatabaseException` and before `$wpdb` is called,
  SQL with parameters that holds a NUL byte, `--` followed by a byte above
  0x7F, or, on a Big5, CP932, GBK, GB18030, SJIS or other connection charset
  not known to be safe (an empty, unknown or alias name such as `cp936`
  included; the safe ones are the UTF-8 names, `ujis`, `eucjpms`, `gb2312`
  and the single-byte charsets), a byte above 0x7F outside a quoted string
  (a backtick identifier included); bind such text as a value. Without parameters, SQL with a `'` or
  `"` run holding a backslash is now scanned for `SET STATEMENT` to its end,
  so a statement that the server may read as `SET STATEMENT` is refused,
  and so is one whose two words are apart by an executable comment marker
  (`SET/*!STATEMENT`) or a byte above 0x7F (latin1 reads 0xA0 as a space);
- declare REST routes through `RestControllerInterface::routes()` (a list of
  `RestRoute`, each a path, one method and an action) or `#[Route]`, and
  access through `#[Auth]`: `registerRoutes()`, the base's `route()`,
  `permissionCheck()`, `adminPermissionCheck()`, `publicPermissionCheck()`
  and `getUser()` are removed, and so are `RequestAuthenticatorInterface`,
  `WpSessionAuthenticator` and `RestRouteMiddlewareInterface`, with no alias.
  A route that used `publicPermissionCheck()` declares `#[Auth(login: false)]`;
  one that used `adminPermissionCheck()` declares a capability of the map; a
  `#[Middleware]` runs through the framework's route middleware. Read both
  registrars and the REST kernel through `Kernel::get()`: their constructors
  now take the REST kernel and the tagged controller locator, and every REST
  controller is a service tagged `middag.rest_controller` (a
  `RestControllerInterface` is tagged for you; tag an attribute-routed one in
  `services()`). An action reads the converted request (`Request`, its
  captures as named arguments, `#[MapRequestPayload]`), never
  `WP_REST_Request::get_param()`; an action that needs WordPress's object
  still types `WP_REST_Request` and gets the one the route callback received; the payload readers of
  `AbstractWpRestController` take a `Request` and read the body only, and the
  base has no constructor. An action's array result is the JSON body itself,
  without a `data` envelope;
- expect REST access to change: a REST route without `#[Auth]` requires login
  (on the imperative registrar it was whatever permission callback the controller passed), a REST route that requires login
  and declares no capability fails the compile (a static action included)
  and is refused by `WpRestKernel::registerRoute()`, a listed route that
  names a static, non-public or magic method is refused, a refusal is 401
  `unauthorized` (with `WWW-Authenticate: Session`), 403 `forbidden` or 403
  `csrf_token_mismatch`, an unsafe request with a cookie needs the `wp_rest`
  nonce in `X-WP-Nonce` or `_wpnonce` and a same-origin `Origin`, `OPTIONS`
  no longer passes the permission callback, and the `Allow` header lists only
  the methods the caller is granted. A `#[Route]` without `methods` now takes
  every method (`WP_REST_Server::ALLMETHODS`, it took `GET`), and a `#[Route]`
  with `host`, `schemes`, `condition`, `options`, `locale`, `format`,
  `stateless` or `alias` fails the registration. A REST route of the kernel
  no longer sends WordPress's CORS headers (any `Origin`, with credentials):
  a route a browser calls from another origin declares `#[Cors]` with its
  origins, and its preflight answers 204 with that policy;
- add front routes with `PublicRouteRegistrar::addRoute($name, $path,
  $controller, $action, $requirements, $methods)` before `register()` on
  `init`, read through `Kernel::get()`: `addRoute($name, $regex, $handler)`
  and `flushRules()` are removed, and so is the registrar's one-argument
  constructor. A front route names a controller action that declares a
  capability or `#[Auth(login: false)]`, never a closure; the route runs only
  when WordPress matched its own rewrite rule (a `?<component>_route=<name>`
  query no longer selects it), through the kernel and its gate, and
  `register()` flushes the rewrite rules once when they change. A front
  route is served only with pretty permalinks: under plain permalinks
  WordPress matches no rewrite rule, so no front route runs. An
  `addRoute()` after `register()`, a second `register()` and a second front
  route on the same path (WordPress keeps one rewrite rule per regex) throw
  `LogicException`: one route lists every method of its path. The front
  entry serves the route `addRoute()` built, never a later route of the
  router with the same name.
  `getRegisteredRoutes()` returns the rule regex the registrar derives from
  the path and the requirements;
- gate every `admin_post_*`, `wp_ajax_*` and menu callback with
  `WpCallbackGate::enforce()` and the methods it accepts (`['POST']` when it
  changes state), a shortcode or a filter that returns domain data with
  `isGranted()`, and a GET action link with `WpNonceVerifier::actionUrl()`
  and `nonceOnSafeMethod: true`; every callback action declares a capability.
  A method list with a safe method (`GET`, `HEAD`, `OPTIONS`, `TRACE`,
  `QUERY`) for an action that is not `#[Csrf(disabled: true)]` passes
  `nonceOnSafeMethod` explicitly (`false` for a page that only renders, a
  Settings page callback included); without it `decide()` and `enforce()`
  throw `LogicException`.
  `enforce()` ends a refusal with `exit` after `wp_die()`, even when a
  `wp_die_handler` returns. A
  method of a class read by id that carries `#[Auth]` and no capability now
  fails the compile;
- build a Settings page with `Kernel::get(SettingsPageRegistrar::class)`:
  `register()` takes a capability key of the map instead of a capability
  (no default; `manage_options` is no longer assumed, and an unmapped key
  throws `LogicException`), WordPress's `options.php` save then checks the
  mapped capability through `option_page_capability_<group>` (a WordPress
  group such as `general` or `options` throws `LogicException`: register
  your fields under a group of your own, and so does a field named after an
  option of WordPress, such as `default_role` or `users_can_register`, or
  after an option another group registered: name your own options), and the page
  goes in the menu through `addPage()`, whose page callback calls the gate
  on the named action before your render. Get `PrivacyRegistrar` from the
  container (its constructor takes the callback gate) and declare
  `#[Auth(capabilities: [...])]` on each provider's `export()` and
  `erase()`: a refused exporter or eraser returns a `WP_Error`, which
  WordPress shows as the error of the request, and a method without a
  capability throws `LogicException` when WordPress calls it. A block `render_callback`, a
  `register_rest_field()` callback and a meta `auth_callback` have no
  library helper: gate them yourself;
- expect an authentication error code outside the closed list of
  `WpAuthenticator` to answer 500 on an admin page and a front route, and
  the `middag:routes:access` command to list the admin, front and REST routes
  with the names prefixed `admin:`, `front:` and `rest:`
  (`WpRouteAccessReport`, whose constructor takes the `WpRestKernel`, so a
  REST route registered directly through `WpRestKernel::registerRoute()` is
  listed too). The command reads the routes when it is created,
  so register the routes before the console builds it: WP-CLI fires no
  `admin_menu`, so load the admin routes from the function that hook calls,
  and make a direct `registerRoute()` call from the function your
  `rest_api_init` hook calls; an admin row shows
  the action's own requirement, not the page capability the admin entry
  joins to it;
- expect a failed CSRF check to answer 403 with `csrf_token_mismatch` on every
  surface, never 419, and no `XSRF-TOKEN` cookie on any response: read the
  token from the `csrfToken` prop or the `X-WP-Nonce` header. A host
  authentication error code outside the closed list of `WpAuthenticator`
  (`WpAuthenticator::NOT_AUTHENTICATED_CODES`) now refuses the REST request
  with a logged 403;
- read the session through `$request->getSession()` or the injected
  `Session` (a `HostSession` over `WpSessionStorage`), flash with
  `AbstractController::flash()` or the `FlashBag`, and empty it with
  `Session::clear()`: `invalidate()`, `migrate()` and `regenerate()` throw
  `HostSessionOwnedException`, because WordPress owns the id and rotates it at
  login and logout;
- store only JSON values in the session (no object, no resource) and keep it
  under 64 KiB (8 KiB for an anonymous visitor): a larger or non-JSON record
  throws `WpSessionPayloadException` at `save()`; keep large data in a table of
  the plugin and its key in the session;
- expect no session in a stateless entry (WP-Cron, Action Scheduler, WP-CLI,
  an Application Password or confirmed bearer request): a write there throws
  `HostSessionInactiveException`, and a stateless REST write no longer needs a
  nonce;
- expect an anonymous visitor who stores session data to get the HttpOnly,
  SameSite=Lax cookie `_middaglib_sid_<hash>` (Secure on https), and that data
  to be dropped, not migrated, at the login; an anonymous session under an
  external object cache is best-effort;
- expect the page to share `csrfToken` (the plugin's nonce), every response
  that used the session or took a token to leave with
  `Cache-Control: private, must-revalidate, max-age=0`, and a flash message to
  be consumed only by a response that shows a page; choose
  `AutoExpireFlashBag` with `WpPluginOptions::$flashBag`;
- call `Kernel::activate()` and `Kernel::deactivate()` from the plugin's
  lifecycle hooks, so the daily session sweep is scheduled and cleared; a
  site that updates in place, or a site of a network activation, gets the
  sweep at its next boot; `uninstall()` deletes every session of the plugin, in
  pages: the visitors' on each site, and the ones of who is signed in. Under an
  external object cache the visitors' expire by themselves;
- read the count of `WpdbConnectionAdapter::execute()` as the number of
  rows affected, a contract of the framework from rc.13: DDL (`CREATE`,
  `ALTER`, `TRUNCATE`, `DROP`, `RENAME`) returns 0, where it returned 1, a
  copying `ALTER TABLE` and `CREATE TABLE ... SELECT` included, and so does
  DDL that wpdb answers with a number (a leading comment, `ALTER/**/TABLE`,
  an executable comment, a byte above 0x7F before the keyword), and a DML
  statement that starts with a comment (`/* note */ UPDATE ...`) returns its
  affected rows, where it returned 0. `Capability::AffectedRows` is removed
  from the framework: delete any check of it. On a site whose
  `wp-config.php` sets `MYSQLI_CLIENT_FOUND_ROWS` in `MYSQL_CLIENT_FLAGS`, an
  `UPDATE` count is the rows matched, not the rows changed, and behind a
  drop-in that answers `query()` without running the statement on the
  connection in `$wpdb->dbh` (a query cache, a router that ran it on another
  handle) the count is the previous statement's (see [Database](#database));
- expect the charset check of SQL with parameters to read the charset of the
  mysqli connection (`mysqli_character_set_name()`) as well as
  `$wpdb->charset`: after `$wpdb->set_charset()` to an unsafe charset, which
  leaves the property as configured, SQL with parameters and a byte above
  0x7F outside a quoted string was sent and is now refused. Change the
  connection charset with `$wpdb->set_charset()`, never with a raw
  `SET NAMES`, which neither this check nor the escape of a bound value can
  see. Under a multi-connection drop-in the check reads the handle last
  used, so every handle must be opened with a safe charset;
- expect `WpdbConnectionAdapter::execute()`, `fetch()`, `fetchAll()` and
  `cursor()` to refuse, with `WordPressDatabaseException` and before `$wpdb`
  is called, SQL with or without parameters that changes the connection
  charset in a statement-level `SET`: `SET NAMES`, `SET CHARACTER SET`,
  `SET CHARSET`, or an assignment to `character_set_client`,
  `character_set_connection`, `character_set_results` or
  `collation_connection` in any scope, alone or in a list, the name bare,
  backticked or double-quoted (an identifier under `ANSI_QUOTES`), and with
  a byte above 0x7F read as whitespace between the tokens (latin1 reads 0xA0
  so). Such SQL was sent
  and left mysqli escaping bound values for the old charset. Change the
  charset with `$wpdb->set_charset()` or `DB_CHARSET` instead. An `UPDATE`
  whose `SET` clause writes a column named `names` or `character_set_client`,
  and a read such as `SELECT @@character_set_client`, are sent as before;
- replace `Http\Client\HttpClient` and `HttpResponse`, removed with no
  alias, with Symfony's `HttpClientInterface` (or the PSR-18
  `ClientInterface`) the container binds: `request()` returns a
  `ResponseInterface`, a refused destination and a transport failure throw
  `TransportExceptionInterface`, and a 4xx or 5xx throws when the content is
  read unless `getContent(false)` is used. The certificate arguments
  `certPath`, `certPassword` and `keyPath` become the request options
  `local_cert`, `passphrase` and `local_pk`. Test with `MockHttpClient`;
- expect the HTTP client to refuse, before it connects, a destination any of
  whose A or AAAA addresses is not public (loopback, private, link-local and
  cloud metadata, CGNAT, every private IPv6 range and every IPv6 form that
  embeds an IPv4 address), an IPv6 literal URL, a scheme other than http and
  https, a port outside `http_allowed_safe_ports`, and such a destination on
  any redirect hop. A site reaches an internal service by allowing its host
  through `http_request_host_is_external`; the link-local ranges and the
  known cloud metadata addresses of [Outgoing HTTP](#outgoing-http-s11),
  `168.63.129.16` included, stay refused for every host. The client reads its proxy from
  `WP_PROXY_*`, never from the environment variables, and refuses, in
  `request()` and in `withOptions()`, a `proxy`, `no_proxy` or `bindto`
  option and the `extra.curl` options that send the request to another
  address, proxy, socket, resolver or URL (`CURLOPT_CONNECT_TO`,
  `CURLOPT_PRE_PROXY`, `CURLOPT_PROXYTYPE`, `CURLOPT_PROXYPORT`,
  `CURLOPT_ABSTRACT_UNIX_SOCKET`, `CURLOPT_DOH_URL`, `CURLOPT_DNS_SERVERS`,
  `CURLOPT_DNS_INTERFACE`, `CURLOPT_DNS_LOCAL_IP4`, `CURLOPT_DNS_LOCAL_IP6`,
  `CURLOPT_ALTSVC`, `CURLOPT_ALTSVC_CTRL`, `CURLOPT_HSTS`,
  `CURLOPT_HSTS_CTRL`, `CURLOPT_REQUEST_TARGET`, matched by curl's option
  number), with Symfony's `InvalidArgumentException` (a
  `TransportExceptionInterface`);
- expect the HTTP client to refuse a redirect from https to http, to the
  same host too, and a site proxy (`WP_PROXY_HOST`) at a link-local, cloud
  metadata or host-agent address, given as an IP literal or as a name; a
  proxy at a private or loopback address is still accepted;
- expect a route without its own `#[Csrf(id: ...)]` to check the plugin's
  default token id, from `middag-io/framework` 2.0.0-rc.15: the component
  name in lower case with every character outside `[a-z0-9_]` turned into
  `_`. Its page nonce action is `<componentName>:<id>` (`acme-shop:acme_shop`),
  no longer `<componentName>:middag`. The `csrfToken` prop carries the new
  nonce; a page rendered before the update, or a client that builds the
  nonce itself with `wp_create_nonce('<componentName>:middag')`, gets a 403
  until it reads the prop again. REST is unchanged: its action is `wp_rest`;
- return from `WpPluginOptions::$bearerTokenCheck` the id of the user the
  token of the request authenticated, or null, instead of a `bool`
  (`Closure(): ?int`): the request is stateless only when that id is the
  current user's (`get_current_user_id()`), so the token itself set the
  user. Confirm only then: another `determine_current_user` filter, such as
  an SSO plugin that signs in from its own cookie, can pick another user,
  and a page of another origin can send that cookie with an attacker's
  token. A check that still returns `true` confirms nothing, so its writes
  need the nonce until it returns the user id;
- expect a REST write by a bearer token that the plugin's
  `bearerTokenCheck` confirms, with no login cookie and no HTTP Basic, to be
  accepted from another origin too: without an ambient credential the
  framework asks the stateless hook before the same-origin check, since a
  browser never attaches a bearer token by itself. A request that carries
  HTTP Basic (an application password) or a credential the server fills in
  (`PHP_AUTH_USER`, `PHP_AUTH_DIGEST`, `AUTH_TYPE`, `REMOTE_USER`, their
  `REDIRECT_` copies, or a verified TLS client certificate,
  `SSL_CLIENT_VERIFY=SUCCESS`, read from the request, `$_SERVER` and
  `$_ENV`) still passes the origin check first, so an application password
  behaves as before. An identity a proxy injects as a request header
  (`X-Forwarded-User` and the like) is not detected;
- rename the uses of the names that said "product" to "plugin", with no
  alias: `Runtime\WpProductOptions` is `Runtime\WpPluginOptions`, the kernel's
  `product()` is `plugin()`, `WpSchemaUpgrader::forProduct()` is
  `forPlugin()`, and `PluginSchemaConformanceTestCase::productPrefix()` is
  `pluginPrefix()`; the named constructor arguments that said `product` (for
  example `Database\WpTableNames::__construct($pluginPrefix)`, which was
  `$productPrefix`, and `$pluginKernel`) say `plugin`, and the kernel's log
  messages name the plugin under the `plugin` context key. WooCommerce's own names
  (`Domain\WooCommerce\ProductReference` and the product capabilities of
  `WooCommerceCapability`) keep the word;
- replace `Support\CacheSupportPsr16`, removed with no alias, with Symfony's
  `Psr16Cache` over the `cache.app` pool the container binds over
  `WpPluginOptions::$cacheGroup`. The transient backend of
  `WpObjectCacheAdapter` stores its values in a new form, so the entries it
  wrote before read as misses once;
- replace `Filesystem\WpUploadsFilesystem`, removed with no alias, with the
  `FilesystemInterface` the container binds, the protected store
  `Filesystem\WpPrivateFilesystem`: the files move from
  `<uploads basedir>/<component>` to
  `<uploads basedir>/middaglib-private/<plugin-slug>-<segment>`, where the
  segment is a random value the site draws once, or to the directory the
  plugin passes as `WpPluginOptions::$privateDirectory` (set it from a
  constant, above the document root where one exists); a stored file is not
  served by its URL, and a path with a dot segment, `web.config` or
  `index.php` is refused. A name is stored only when it has an extension and
  every extension of every segment is on the inert list
  `txt`, `csv`, `json`, `pdf`, `png`, `jpg`, `jpeg`, `gif`, `zip`, `tar`, `gz` and `bin` (`report.txt` and `archive.tar.gz` are stored;
  `page`, `notes.md`, `key.pem`, `v1.2.txt`, `a.php.txt` and
  `report.xslt` are refused): rename what you store, for example a key to
  `key.bin` or `key.txt`. The deny files also send
  `X-Content-Type-Options: nosniff` and `Content-Disposition: attachment`
  where the server reads them. The store encrypts nothing and adds no
  MAC: encrypt a secret before you write it. Add the nginx rule of
  [Protected store](#protected-store). Keep files that must be public in the
  media library;
- type-hint `TransactionManagerInterface` for the transaction boundaries:
  the container binds `Database\WpTransactionManager` (`@api`) over
  the connection adapter. Inside an open boundary a failure rethrows and
  undoes only the inner work; the outer boundary decides. The transaction
  belongs to the `$wpdb` connection: a boundary another plugin opens inside
  yours is a savepoint and commits with yours. `afterCommit()` keeps a work
  for after the outermost commit, whichever plugin opened it. The copies of this package
  that the plugins on a site bundle share that state through the
  `middaglib_transaction_state` property of `$wpdb`, a `stdClass` with only
  the types of PHP: `version` (2), `by`, `depth`, `ended`, `session`,
  `rollbackOnTimeout`, `joined`, `frames`, `works`, `running` and
  `listeners` (the shape is on `WpdbConnectionAdapter`). It is part of the
  promise: it does not change in the 2.x, and `version`, `depth`, `ended` and
  `by` keep their name and meaning in every version. Only the library writes
  it. Through `listeners` each copy knows when a boundary of another one opens
  and ends, so an e-mail, a call to another system and the cache of your
  plugin respect the transaction of another plugin too.
  Inside a transaction that other code opened straight through `$wpdb`, which
  the library asks the server about before each outermost boundary, yours is a
  savepoint: that code saves or undoes your work with its own, the work of
  `afterCommit()`, asked inside or outside a `transaction()`, does not run
  and the log names the plugin. When that
  transaction ends before your work, `WpOuterTransactionEndedException` is
  always thrown, by `executeGraceful()` too. With `autocommit` off a
  transaction is always open: a change of the tables is sent there, with one
  warning in the log for each request.
  Beside a state of another version, or another value, an adapter writes
  nothing there and opens no boundary (it throws
  `WordPressDatabaseException`, which says to update the two plugins, and the
  administration shows it), since the copy that left it may hold an open
  transaction. A plain write is still sent, as a part of what is open, unless
  the server ended that transaction or the state cannot be read; the work of
  `afterCommit()` does not run while something may be open, and the log says
  so. A change of the tables while a transaction is open, of your plugin or of
  another one, is refused: `execute()` as said below, and
  `WpDbDeltaSchemaBuilderAdapter` and `WpSchemaUpgrader` with
  `WpTransactionOpenException`, because the server would save that transaction.
  When the work fails and the server had already ended the transaction, the
  exception says that part of the work may be saved. `executeGraceful()` refuses
  an operation that returns a `Throwable` with a `LogicException`. When the
  server ends the transaction (a deadlock, MariaDB's record changed since
  last read (1020), DDL, a lock wait timeout when
  `innodb_rollback_on_timeout` is ON, or a session it dropped and wpdb
  replaced), the adapter throws `WordPressDatabaseException`, refuses every
  further write in the boundary (`execute()`, `insert()`, `update()`,
  `delete()`) and never reports a commit; work before and
  after that point may be committed. This holds for a statement sent
  straight through `$wpdb` too, such as a WordPress core write whose error
  wpdb swallows: the outermost boundary holds a savepoint of its own, whose
  release before the `COMMIT` fails once the server ended the transaction. A
  failed nested boundary then throws that exception, with the original as
  its previous. A failed boundary whose rollback cannot run on the session
  that started the transaction (wpdb reconnected, or a read/write-splitting
  drop-in such as HyperDB read from a replica) still sends a plain
  `ROLLBACK`, which such a drop-in routes to the primary, before it throws,
  so it never leaves the transaction open; a nested one rolls back the whole
  transaction then. With InnoDB's default, a lock wait timeout rolls back
  only its statement. `execute()` refuses inside a boundary DDL (`CREATE`,
  `ALTER`, `DROP`, `TRUNCATE`, `RENAME`, the `TEMPORARY` forms included,
  although they do not commit) and every statement that ends the open
  transaction or may end it, read by its first keyword, with and without
  the text of each version-gated executable comment (`/*!NNNNN ... */`,
  MariaDB's `/*M! ... */`), which a server may skip: transaction control
  (`COMMIT`, `ROLLBACK`, `BEGIN`, `START`, `RELEASE`, `XA`, and a `SET` of
  `autocommit` in any scope, quoted or not), the statements MySQL 8.4 and
  MariaDB 11.4 commit the open transaction before (`LOCK`, `UNLOCK`,
  `OPTIMIZE`, `ANALYZE`, `REPAIR`, `CHECK`, `FLUSH`, `GRANT`, `REVOKE`,
  `RESET`, `INSTALL`, `UNINSTALL`, `IMPORT`, `LOAD INDEX`, `CACHE INDEX`,
  `SET PASSWORD`, `STOP`, `CHANGE`, `BACKUP`, `SHUTDOWN`), and the
  statements whose body it does not read (a compound statement outside a
  routine: `IF`, `CASE`, `WHILE`, `LOOP`, `REPEAT`, `FOR`, `BEGIN NOT
  ATOMIC` or a block that opens with a label, and under MariaDB's
  `sql_mode=ORACLE` a block that opens with `DECLARE` or a `<<label>>`;
  `CALL`; `EXECUTE`, MariaDB's
  `EXECUTE IMMEDIATE` included). It also refuses a `SAVEPOINT` with a
  name the adapter reserves (`wp_adapter_sp_<n>`, with or without more after it, bare or quoted, in any
  case), which would replace the savepoint a failed boundary rolls back
  to. Not guarded: `fetch()` and `fetchAll()`, which are reads; a
  statement sent straight through `$wpdb`; and a second statement a
  drop-in that allows several per query runs after the first. The savepoint the
  outermost boundary holds is the backstop for the statements that end the
  transaction: its release fails, and the boundary rolls back and throws
  instead of committing. A rollback does not undo a write to a table without
  transactions (MyISAM).
  `WpdbConnectionAdapter::transactionDepth()` and the nullable
  `WpPluginOptions::$privateDirectory` are new and additive;
- expect the plugin schema SQL to quote every name and to carry the integer
  display width MariaDB reports (`BIGINT(20)`), so on MariaDB an upgrade no
  longer reports a type change for the integer columns, and a reserved word
  is a usable key or column name; run
  `Database\Schema\Conformance\PluginSchemaConformanceTestCase` in the
  plugin's integration suite over its schema classes;

## Lifecycle

- **Support starts at `2.0.0`.** The first supported release carries the
  compatibility promise, the deprecation policy and the security fixes described
  below. The `CHANGELOG` records every release.

## Versioning from `2.0.0`

From `2.0.0`, the open-source `middag-php-*` libraries (`ui`, `framework`, `moodle`, `wordpress` and the `demo-standalone` example) share the MAJOR version. MINOR and PATCH releases are per library. Each library requires its siblings with `^2.N`, where `N` is the lowest MINOR it needs, so Composer installs a compatible set. Require each package you import with `^2.0`, or with the MINOR whose features you use.

A PATCH carries fixes only. A MINOR carries additive `@api` changes. A MAJOR carries breaking `@api` changes, following [Deprecation](#deprecation). The one rare exception, a break of the host itself, is in [Extending](#extending).

**The result of a public piece is part of the promise,** as its name and its shape are: what it answers, the value it takes when nobody gives one, what it saves, what it accepts and what it refuses. The words of a message, the speed and a new field are not.

**An improvement that changes a result arrives turned off,** in a MINOR: the changelog says what changes and how to turn it on, and it becomes the default only in a MAJOR. The correction of a defect or of a security failure holds at once. It is a defect when the documentation or a test says that the result should be another one.

A platform floor (the lowest PHP version or the lowest Symfony line) rises only in a MAJOR. Support for a new PHP version or a new Symfony LTS line is added in a MINOR.

The supported host versions belong to this adapter. Adding a host version is a MINOR. Dropping a host version whose upstream support has ended is not a breaking change and ships in a MINOR, unless the WordPress rule below says otherwise.

The WordPress support window is the latest major and the ones before it that did not leave yet: now 7.0, 7.1 and 7.2. A major leaves the window 6 months after the new major ships. A security backport that WordPress ships for an older major as a courtesy does not keep that major in the window.

One copy of this library is loaded per PHP process. PHP keeps the classes of the first autoloader that resolves them, so on a site with several plugins built on this adapter the version that loads first serves all of them. Every plugin on the site must accept the loaded version, and a plugin that needs a newer MINOR must say so in its own requirements.

The supported databases are MySQL and MariaDB, in their LTS series: MySQL 8.0 and 8.4, MariaDB 10.11 and 11.4. The `$wpdb` concretes (`Database\WpdbConnectionAdapter`, `Database\WpdbSqlDialect` and `Persistence\Query\WpdbConditionCompiler`) are tested against each of them, and a database series follows the same rule as a host version.

The full rules (lifecycle, what a patch, minor and major may carry, the
supported surface and the compatibility matrix) are on
[Versioning and compatibility](https://docs.middag.dev/libraries/reference/versioning-and-compatibility).
The platform and the CI jobs are on
[Platform](https://docs.middag.dev/libraries/reference/platform).

## Enum evolution

Whether an enum can grow in a MINOR depends on what happens to a value the
consumer does not know. This mirrors the policy in
[`middag-io/ui` `API-STABILITY.md`](https://github.com/middag-io/middag-php-ui/blob/main/API-STABILITY.md#enum-evolution-on-the-wire).

- **Control enums** drive behavior and reject an unknown value instead of
  guessing. Adding a case to one is a **MAJOR** change.
- **Open or presentational enums** reach a consumer that falls back safely on a
  value it does not know. Adding a case to one is a **MINOR** change.
- Removing or renaming a case is always a **MAJOR** change, for both kinds.

The `@api` enums of this adapter are listed below by kind. A new `@api` enum
is classified when it is added and joins the table.

- **Input catalogue.** A value set the consumer picks from to describe what it
  registers. The adapter handles every case it ships, so a new case is a
  **MINOR** change. Consumer code that matches on one keeps a `default` arm.
- **Control.** Every other `@api` enum: a new case is a **MAJOR** change.
  The capability catalogues mirror WordPress capabilities and classify each
  case as meta or primitive in `isMeta()`; `CheckStatus` is ranked by an
  exhaustive `match`; `CheckScope` decides whether a boot report covers
  rendering; `WpScheduleTarget` decides where a recurring command runs, and
  `WpSurface` which stored address is the origin of a request.

| Enum | Kind |
|---|---|
| `Bus\WpScheduleTarget` | control |
| `Cron\Enum\CronInterval` | input catalogue |
| `Diagnostics\Enum\CheckScope` | control |
| `Diagnostics\Enum\CheckStatus` | control |
| `Http\WpSurface` | control |
| `Security\Enum\WooCommerceCapability` | control |
| `Security\Enum\WpCapability` | control |
| `Settings\Enum\FieldType` | input catalogue |

## Deprecation

A removal or incompatible change of an `@api` element ships only in a MAJOR, apart from the one rare exception of [Extending](#extending). Where possible it is announced first in a MINOR of the current MAJOR: the element carries `@deprecated` naming its replacement, the changelog lists it, and code that still runs emits an `E_USER_DEPRECATED` notice where PHP can raise one. A change that cannot be deprecated in place, such as a new abstract method on an interface or a changed signature, ships in a MAJOR with an entry in `UPGRADING.md`.

## Support

Fixes go to the latest MINOR of the current MAJOR, as PATCH releases. What a previous MAJOR receives after the next one ships, and for how long, is in [Versioning and compatibility](https://docs.middag.dev/libraries/reference/versioning-and-compatibility).

## How releases are cut

Releases are cut by release-please from Conventional Commits. The contributor rules, the version check included, are in [`CONTRIBUTING.md`](CONTRIBUTING.md).

## Ports

The copy of the table "Ports and their WordPress ends" of WP-006 (rule 11);
`Tooling\PortMatrixTest::theApiStabilityMatrixEqualsTheTable` keeps the two
equal. Every contract that the framework calls and a host implements has one
row: the class (A to E), the WordPress class, the mark and the test that
proves it.

WordPress classes are under `Middag\WordPress\` and are `@api` unless the mark says otherwise. A concrete that only `WpBootstrap::configure()` names is `@internal`, and the promise of its port is the framework interface's. The current `@api` concretes stay `@api`. The proof column names the kit subclass by its class under `tests/`, at the path the owner record fixes; the clauses are those of the kit piece in FW-024.

**Class A: common ports, full promise**

| # | Framework port | WordPress end | Mark | Proof | Owner |
|---|---|---|---|---|---|
| 1 | `BootstrapInterface` | `Runtime\WpBootstrap` (instance `configure()`) | full | `WpBootstrapConformanceTest` (rule 8) | WP-011 |
| 2 | `HostComponentContextInterface` | `Runtime\WpComponentContext` | full | `WpComponentContextConformanceTest` | WP-006 |
| 3 | `ConfigResolverInterface` | `Config\WpConfigResolver` | full | `WpConfigResolverConformanceTest` (`seed()` writes the option the resolver reads) | WP-006 |
| 4 | `MaintenanceGateInterface` | `Runtime\WpMaintenanceGate` (`@internal`) | full (port) | `WpMaintenanceGateConformanceTest` (`enterMaintenance()` writes the drop-in file, `leaveMaintenance()` deletes it) | WP-006 |
| 5 | `HookfileLoaderInterface` | `Runtime\Loader\WpHookfileLoader` | full | `WpHookfileLoaderConformanceTest` (the factory points the loader's path filter at `$directory`) | WP-006 |
| 6 | `ConnectionAdapterInterface` with `SqlDialectInterface` | `Database\WpdbConnectionAdapter` with `Database\WpdbSqlDialect` | full | `WpdbConnectionDialectConformanceTest` | WP-012 |
| 7 | `VersionTrackerInterface` | `Persistence\VersionTracker` | full | `WpVersionTrackerConformanceTest` | WP-012 |
| 8 | `FilesystemInterface` | `Filesystem\WpPrivateFilesystem`, the protected store: `<uploads basedir>/middaglib-private/<plugin slug>-<segment>` (a random segment the site draws once) or `WpPluginOptions::$privateDirectory`, with the controls b and d of the container dump (WP-011); no encryption and no MAC | full | `WpFilesystemConformanceTest` and `WpPrivateFilesystemTest` | WP-006 |
| 9 | `UserContextResolverInterface` | `Bus\WpUserContext` | full | `WpUserContextConformanceTest` (`actAsUser()` calls `wp_set_current_user()`) | WP-006 |
| 10 | `AuthenticatorInterface` with `CapabilityCheckerInterface` | `Http\Auth\WpAuthenticator` with `Security\WpCapabilityChecker` and `Security\WpCapabilityMap` | full | `WpKernelAccessConformanceTest` and `WpRestAccessConformanceTest` on the stubs, `WpKernelAccessOnWordPressTest` and `WpRestAccessOnWordPressTest` on a real WordPress (all extend `AccessConformanceTestCase`), and `WpRestPermissionCallbackAgreesWithTheGateTest` | WP-008 |
| 11 | `CsrfTokenVerifierInterface` | `Security\WpNonceVerifier` | full | `WpNonceVerifierConformanceTest` | WP-004 |
| 12 | `ResponseEmitterInterface` | `Http\WpResponseEmitter` | full | `WpResponseEmitterConformanceTest` | WP-007 |
| 13 | Symfony mail `TransportInterface` | `Mail\WpMailTransport` (`@internal`) | full | `WpMailTransportConformanceTest` | WP-012 |
| 14 | Symfony `TranslatorInterface` with `TranslationProbeInterface` | `Translation\WpTranslator` | full | `WpTranslatorConformanceTest` | WP-012 |
| 15 | Symfony cache `AdapterInterface` | `Cache\WpObjectCacheAdapter` | full | `WpObjectCacheAdapterConformanceTest` and `WpTransientCacheAdapterConformanceTest` (one per backend) | WP-012 |
| 16 | Symfony `HttpClientInterface` as a guarded decorator | the framework's `GuardedHttpClient` with `Http\Client\WpDestinationGuard` (`@internal`) | full | `WpHttpClientDecoratorConformanceTest` | WP-012 |
| 49 | `RecurringTurnInterface` | `Bus\WpRecurringTurn` (`@internal`), a named lock of the database | full (port) | `WpRecurringTurnConformanceTest` (`whileAnotherProcessRuns()` takes the lock on a second connection) | WP-010 |
| 51 | `StoredMessagesInterface` | `Bus\WpStoredMessages` (`@internal`): the actions of Action Scheduler, the events of WP-Cron and the failure table | full (port) | `WpStoredMessagesConformanceTest` | WP-010 |
| 52 | `RecurringTurnStoreInterface` | `Bus\WpRecurringTurnStore` (`@internal`), one option for each declaration with a run in a queue, read and written in the table | full (port) | `WpRecurringTurnStoreConformanceTest`, `QueuedRecurringRunTest` (real processes) | WP-010 |

**Class B: host ports**

| # | Framework port | WordPress end | Mark | Proof | Owner |
|---|---|---|---|---|---|
| 17 | `HostEventBridgeInterface` | `Bus\WpHostEventBridge` | host port | `WpHostEventBridgeTest::dispatchBroadcastsANativePrefixedAction` | WP-011 |
| 18 | `ConditionCompilerInterface` | `Persistence\Query\WpdbConditionCompiler` | host port | `WpdbConditionCompilerTest::equalityEmitsANamedPlaceholder` | WP-012 |
| 19 | `SchemaBuilderAdapterInterface` | `Database\Schema\WpDbDeltaSchemaBuilderAdapter` | host port | `WpSchemaIndexConformanceTest` for the indexes, `WpDbDeltaSchemaBuilderAdapterTest::appliesAdditivelyAndRefusesAlteration` | WP-012 |
| 20 | `HostSessionStorage` | `Http\Session\WpSessionStorage` | host port | `WpSessionStorageConformanceTest` | WP-013 |
| 21 | `TransactionManagerInterface` | `Database\WpTransactionManager` | `@api` | `WpTransactionManagerTest::executeAtomicRollsBackAndRethrows` | WP-012 |
| 22 | `ComponentNameResolverInterface` | `Runtime\WpComponentNameResolver` | `@api` | `WpComponentNameResolverTest::returnsThePluginSlug` | WP-006 |
| 23 | `FacadeLoaderInterface` | `Runtime\WpFacadeLoader` | `@api` | `FacadeSlotBootTest::aPluginOnTheDefaultFacadeSlotIsRefusedAtBoot` | WP-011 |
| 47 | `HostLoginPolicyInterface` | refused: WordPress core has no site-wide forced login, so an end would always answer false. No end is bound, the framework's default policy stays, and a plugin that wants a private site registers its own policy | host port | `WpBootstrapTest::bindsNoHostLoginPolicy` | WP-008 |

**Class C: services the standalone provides**

| # | Framework port | WordPress end | Mark | Proof | Owner |
|---|---|---|---|---|---|
| 24 | `PasswordHasherInterface` | none bound; the default stays. WordPress offers `wp_hash_password()` (`pluggable.php:2747`) for its own users, and the adapter never hashes a WordPress user's password | full | `WpBootstrapTest::leavesClassCDefaultsToFrameworkDefaults` | WP-006 |
| 25 | `SignatureVerifierInterface` | none bound; the default stays. `wp_hash()` (`pluggable.php:2713`) is a site-keyed hash, not a verifier of a third party's signature | full | same test | WP-006 |
| 26 | `ErrorReporterInterface` | none bound; the framework default `NullErrorReporter` stays. WordPress offers the PHP error log through `WP_DEBUG_LOG` (`load.php:578`) | full | same test | WP-009 |
| 27 | `ProfileCollectorInterface` | none bound; the default stays | full | same test | WP-006 |
| 28 | `SecretRedactorInterface` | the framework's `DefaultSecretRedactor`, bound by `configure()` with the WordPress fragments (`nonce`, `cookie`, `session`, `wordpress_logged_in`, `wordpress_sec`, `salt`); no WordPress class | full | `WpSecretRedactionTest::wordpressKeysAreRedacted` | WP-009 |
| 29 | `ActorResolverInterface` | `Logging\WpActorResolver` | full | `WpActorResolverTest::valuesByEntry` | WP-009 |
| 30 | `OriginResolverInterface` | `Logging\WpOriginResolver` | full | `WpOriginResolverTest::valuesByEntry` | WP-009 |
| 31 | PSR-3 `LoggerInterface` | `Logging\WpErrorLogLogger` as the inner logger of `FailSafeLogger(RedactingLogger(inner))` | full | `WpErrorLogLoggerTest::createsNoFileAndRaisesNoError` | WP-009 |
| 32 | `ExceptionRendererInterface` | `Http\WpExceptionRenderer` (`@internal`) | full | `WpExceptionRendererTest::isBoundAsTheFrameworkRenderer` | WP-009 |
| 33 | Messenger host transport (`SenderInterface`, `ReceiverInterface`, `TransportInterface`, `ListableReceiverInterface`) | `Bus\WpActionSchedulerTransport` (send side over Action Scheduler with the WP-Cron fallback; its receive side is inert), `Bus\WpActionReceiver` (`@internal`, one delivery) and `Bus\WpFailureTransport`, built from the DSN by `Bus\WpActionSchedulerTransportFactory` (`@internal`) and `Bus\WpFailureTransportFactory` (`@internal`) | full | `WpHostReceiverConformanceTest` and `WpHostTaskFailureSemanticsTest` | WP-010 |
| 34 | `RecurringCommandCatalog` (read API) | `Bus\WpRecurringProjection::plan()` with `Bus\WpRecurringScheduler` (`@internal`) and `Bus\WpMessengerHooks` (`@internal`) | full | `WpRecurringProjectionTest::refusesSixFieldsHashedAndUnknownMacros` | WP-010 |
| 48 | `InputTimeZoneProviderInterface` | `Http\WpInputTimeZoneProvider` (`@internal`), the site time zone (`wp_timezone()`: the `timezone_string` option, or `gmt_offset` as a fixed offset; WordPress has no time zone per user). `configure()` binds it; a plugin binds another end in `services()` | full | `WpInputTimeZoneProviderTest::thePluginBindsItByTheInterfaceIdBeforeOrAfterTheDefaults` and `WpInputTimeZoneProviderTest::theBootstrapReadsInTheSiteZoneAndAPluginMayChooseAnother` | WP-006 |

Row 32 is a class C port that FW-024 leaves out of its table: the framework binds `DefaultExceptionRenderer` and a host overrides it (FW-010). This record classifies it. `PortMatrixTest` carries the row until the framework table has it.

**Class D: concepts both adapters have and the framework has no port for**

| # | Concept | WordPress end | Mark | Proof | Owner |
|---|---|---|---|---|---|
| 35 | Router | `Http\Routing\WpRouter` with `Http\Contract\RouterInterface` | host-specific | `WpRouterSignatureConformanceTest` (`createRouter(): UrlGeneratorInterface`) and `WpRouterTest::implementsTheAdapterContract` (coded) | WP-007 |
| 36 | The host's own authentication objects behind the authenticator port | `WP_User` and the WordPress session, read only inside `WpAuthenticator`; `RequestAuthenticatorInterface` leaves | host-specific | `WpAuthenticatorTest::implementsTheFrameworkInterface` and `NoParallelAuthenticationTest::noRequestAuthenticatorNoWpHttpKernelNoNonceAttributeNoCsrfGuard` | WP-008 |
| 37 | Capability registries and definitions, with `CapabilityDefinitionInterface` | `Security\CapabilityRegistrar`, `Security\Enum\WpCapability`, `Security\Enum\WooCommerceCapability`, `Security\Enum\CapabilityEnumInterface`; a definition class of the plugin implements `CapabilityDefinitionInterface`, which `configure()` autoconfigures with the tag `Http\CapabilityDefinitionLocator` (`@internal`) reads | host-specific | `CapabilityRegistrarTest::registerGrantsEveryDeclaredCapabilityPerRole` (coded) | WP-008 |
| 38 | Plugin schema upgrade | `Database\WpTableNames`, `Database\Schema\WpMigrationRunner`, `Database\Schema\WpSchemaUpgrader` and the package-owned test case `Database\Schema\Conformance\PluginSchemaConformanceTestCase` (it is not a piece of the FW-024 kit) | host-specific | `WpSchemaUpgraderTest::runsOnceUnderALockAndKeepsVersionOnFailure`, `WpMigrationRunnerTest::installsAndUpgradesThroughTheAdapter`, `WpTableNamesTest::buildsPhysicalNamesAndFollowsSwitchToBlog` and `FixtureDomainSchemaTest` (a real database) | WP-012 |
| 39 | Settings screens | `Settings\SettingsPageRegistrar` (a mapped capability key, no default), `Settings\SettingsRegistrar` (`@internal`) and the builders under `Settings\` | host-specific | `FieldRendererTest` (coded), `SettingsPageRegistrarAccessTest::takesAMappedKeyWithNoDefault` (coded) | WP-008 |
| 40 | Privacy providers | `Privacy\PrivacyRegistrar` with `Privacy\Contract\PersonalDataProviderInterface` | host-specific | `PrivacyRegistrarTest::registeredExporterFilterDispatchesToTheProviderEndToEnd` (coded) | WP-006 |
| 41 | The host's Inertia bootstrap | `Http\Inertia\InertiaAdapter` | host-specific | `InertiaAdapterWireTest::assetVersionSkewOnAGetVisitReturns409WithLocation` (coded) | WP-007 |
| 42 | Library versions across plugins on one site | `Runtime\WpLibraryVersionNotice` (`@internal`), the WordPress implementation of `LibraryVersionNoticeInterface` (FW-016) | host-specific | `WpLibraryVersionNoticeTest::aNonAdministratorNeverSeesTheNotice` | WP-011 |
| 43 | Host CSRF attributes | none: the former `Nonce` attribute of the package's security namespace left it; routes declare `#[Csrf]` (FW-021) | host-specific | `NoParallelAuthenticationTest::noRequestAuthenticatorNoWpHttpKernelNoNonceAttributeNoCsrfGuard` | WP-004 |

**Class E: asymmetric between hosts**

| # | Framework port | WordPress end | Mark | Proof | Owner |
|---|---|---|---|---|---|
| 44 | `HostKernelInterface` | `Runtime\WpKernel`, the abstract base of each plugin's `final class Kernel`, with the static entries keyed by `static::class` | `@api` (framework) | `KernelSignatureTest::theBaseImplementsTheStaticContract` and `KernelSlotPerPluginTest::twoPluginKernelsKeepTheirOwnInstance` | WP-011 |
| 45 | `ModuleLoaderInterface` | the framework's `ModuleLoader`, driven by the module rows that the consumer's composition passes; the package ships no loader class | `@api` (framework) | `BuildOrderTest::theStepsRunInTheDocumentedOrder` | WP-011 |
| 46 | `ServiceLoaderInterface` | refused: `ServiceDiscovery` (FW-022) is the one discovery and reads a plugin directory like any other, so a host loader adds a second scan | `@api` (framework) | `NoSecondDiscoveryTest::noClassImplementsServiceLoaderInterface` | WP-006 |
| 50 | `DeclaresCapabilitiesInterface` | `Security\WpCapabilityChecker`, which answers from the plugin's `WpCapabilityMap`: a key outside the map is denied to everybody, so the answer is certain | `@api` (framework) | `WpCapabilityCheckerTest::onlyAKeyOfTheMapIsDeclaredWhoeverHasIt` | WP-008 |

## The contracts this adapter fulfils

The adapter does not define the host-bridge contracts — it implements the ones
declared in `middag-io/framework`. Depend on the **framework**
`@api` interface, not on the WordPress concrete:

| Framework contract (`@api` in framework) | WordPress implementation | Stability here |
|---|---|---|
| `ConnectionAdapterInterface` | `Middag\WordPress\Database\WpdbConnectionAdapter` | `@api` |
| `SqlDialectInterface` | `Middag\WordPress\Database\WpdbSqlDialect` | `@api` |
| `ConfigResolverInterface` | `Middag\WordPress\Config\WpConfigResolver` | `@api` |
| `UserContextResolverInterface` | `Middag\WordPress\Bus\WpUserContext` | `@api` |
| `ConditionCompilerInterface` | `Middag\WordPress\Persistence\Query\WpdbConditionCompiler` | `@api` |
| Symfony `TranslatorInterface` and `TranslationProbeInterface` | `Middag\WordPress\Translation\WpTranslator` | `@api` |
| `MaintenanceGateInterface` | `Middag\WordPress\Runtime\WpMaintenanceGate` | `@internal` |
| `BootstrapInterface` | `Middag\WordPress\Runtime\WpBootstrap` | `@api` |
| `InputTimeZoneProviderInterface` | `Middag\WordPress\Http\WpInputTimeZoneProvider` | `@internal` |

The adapter also implements the framework's host-context, event-bridge and
component-name seams (`WpComponentContext`, `WpHookfileLoader`, …). Those are
`@api` here because a consumer instantiates and registers them at boot — the same
rule that makes the `@api` rows above public. It does not license depending on
their shape: type-hint the framework contract, name the concrete only to wire it.

## Routing

`Middag\WordPress\Http\Routing\WpRouter` follows the common surface of an
adapter router declared by `middag-io/framework`. It implements the
framework's router contract and Symfony's `UrlGeneratorInterface`.

- **`register(..., array $requirements = [], array $methods = [])`.** An empty
  `$methods` list means any method; it is passed to the Symfony `Route` as is,
  and the `Route` upper-cases the methods you give. There is no default
  method.
- **`generateUrl()` and `generate()` return the same string.** An unknown route
  name throws `RouteNotFoundException`; a missing mandatory parameter throws
  `MissingMandatoryParametersException`; a parameter that fails its
  requirement throws `InvalidParameterException`. Neither returns `''`.
  `ABSOLUTE_URL` takes scheme, host and port from the context (the stored
  `siteurl` before `initializeContext()`, the request's front origin after);
  the base URL is empty, so it is not a wp-admin URL. `NETWORK_PATH` throws.
- **`getContext()` never returns `null`.** The router builds a context on
  construction and `initializeContext()` replaces it with the one the request
  factory built.
- **No default routes.** `registerDefaultRoutes()` and the `/404` route are
  gone, and so are global requirements. Register every route you need.
- **Class-level `#[Route]` contributes its path prefix and its name prefix
  only.** With the current framework release, class-level methods and
  requirements are discarded; declare them on each method-level `#[Route]`.
  The attributes are read through Symfony's `AttributeClassLoader`.
  `RestPathTranslator` keeps route defaults, optional placeholders, escaped
  literals and the separator when it builds a REST path.
- **A route default reaches the action.** A default declared only on
  `#[Route(defaults: [...])]` is carried with the route and written as a
  request attribute, under the URL captures: a capture of the same name always
  wins, as in Symfony. WordPress itself passes the captures and nothing else,
  so the adapter carries the defaults in the route args and merges them when it
  converts the request. Symfony's own keys (`_controller` and anything else
  prefixed with `_`) are the framework's business and are left out; `locale:`
  is refused outright at registration, because a WordPress REST route cannot
  honour it.
- **`#[Route(env: ...)]` is honoured.** Both route surfaces build their default
  `RouteLoader` with the host's route environment, mapped from the framework's
  environment by `RouteEnvironment::fromFrameworkEnvironment()`, so a route or
  a class that declares `env` loads only in that environment. Passing a loader
  of your own replaces that default, env included.

WordPress owns matching on its own surfaces, so a few results differ from a
plain Symfony router:

- **REST.** WordPress matches the route. A request with a method the route does
  not declare gets `404` with code `rest_no_route`, not `405`.
- **A route name does not generate a REST URL.** Use `rest_url()` for a REST
  endpoint; `generate()` covers admin routes.
- **Admin.** A trailing slash on the request path is trimmed before matching.

## Response emission

Every entry of the plugin (admin page, front route, REST route) sends its
response through `Http\WpResponseEmitter`, the framework's
`ResponseEmitterInterface` on WordPress (WP-007, rules 11 to 13). The container
binds the framework interface to it.

- **The response's status wins.** The emitter sends a status line of its own,
  which replaces the one WordPress may have sent (`status_header()` in
  `WP::handle_404()` runs before `template_redirect`).
  `Integration\Http\FrontStatusOverHttpTest::aPublicRouteAfterHandle404AnswersItsOwnStatus`.
- **One value per header, cookies appended.** The first value of each header
  replaces what WordPress queued (`nocache_headers()`, the admin
  `Content-Type`), later values append, and `Set-Cookie` always appends.
  `Http\WpResponseEmitterTest::firstValueReplacesAndLaterValuesAppend`,
  `Http\WpResponseEmitterTest::oneCacheControlReachesTheClient`,
  `Conformance\WpResponseEmitterConformanceTest`.
- **Bodies stream.** The body goes through `sendContent()`; the emitter never
  ends the request: the entry does, after the kernel's `terminate()`.
  `Http\StreamedResponseEmissionTest::streamedAndBinaryFileResponsesStream`,
  `Http\WpResponseEmitterTest::neverEndsTheRequest`,
  `Http\EntryResponderTest::theEntryEmitsThenTerminatesThenEnds`.

### Consumer impact

- `Http\Contract\ResponseEmitterInterface` and `Http\PhpSapiEmitter` are
  gone, with no alias. A plugin that typed the old interface types the
  framework's `Middag\Framework\Http\Contract\ResponseEmitterInterface`
  (`emit(Response $response): void`); its `status()`, `header()`,
  `redirect()`, `write()` and `terminate()` have no replacement: build a
  `Response` and emit it.
- `AdminRouteRegistrar` and `PublicRouteRegistrar` take a `WpResponseEmitter`
  where they took the old interface; the container passes it.
- `SettingsPageRegistrar` no longer takes an emitter: it echoes the section
  description and the fields inside the Settings API callbacks.
- `WpRestKernel` takes an optional `WpResponseEmitter` in place of the old
  emitter: a REST response WordPress cannot serve as JSON goes out through it.
- The constructors' new last positions are `@internal` test seams, not
  contract: `$sapi` of `WpResponseEmitter` and `WpRestKernel`, `$end` of
  `AdminRouteRegistrar` and `PublicRouteRegistrar`. A plugin leaves them at
  their defaults.
- `InertiaAdapter::isInertiaRequest()` takes the request, not the server
  array: `isInertiaRequest(array $server)` becomes
  `isInertiaRequest(Request $request)` and reads the `X-Inertia` header of the
  request the entry built. A caller passing `$_SERVER` passes the `Request` it
  handles instead.

## Serving plugin

In one WordPress request, only the plugin whose registered handler
WordPress dispatched handles a main request (WP-011, "Serving plugin"): the
admin page on `admin_init`, the matched front route on `template_redirect`, or
the outermost route of a REST request: the first dispatch whose route and
method are the ones WordPress serves, so a `rest_do_request()` made before it
(on `rest_api_init`, say) does not take its place. Every other handling in that request
(another plugin inside the page, a nested `rest_do_request()`, a batch item, a
second handling of the same request) is a sub-request of its own plugin, so
its Inertia, flash and CSRF-token listeners write nothing into the served
response, and it arms no `terminate()`.
`Runtime\ServingPluginTest::onlyTheServingEntryHandlesAMainRequest`,
`Runtime\ServingPluginTest::aGuestPluginWritesNothingIntoTheServingResponse`,
`Runtime\ServingPluginTest::aBatchItemIsASubRequest`; over real HTTP,
`Integration\Http\ServingPluginOverHttpTest::aNestedRestDoRequestIsASubRequestThatNeverServes`.

### Consumer impact

- Before, each plugin's REST kernel handled its first route as a main
  request, whatever the other plugins did, and the admin and front entries
  always did. Now one plugin per request does: a guest plugin's handling is a
  sub-request, and an Inertia page it renders there is refused.
- `WpRestKernel` takes an optional `HostComponentContextInterface` as its
  last argument; the container passes the plugin's.

## Errors and logging

WP-009. The container's `LoggerInterface` is
`FailSafeLogger(RedactingLogger(inner))`: a plugin replaces the inner logger
(`middag.wordpress.logger.inner`, a `WpErrorLogLogger` by default), and a
plugin that binds `LoggerInterface` itself, by definition or alias, replaces
the inner logger too. The redaction and fail-safe decorators always stay.
A logger that `set()` would give after the start (a synthetic service, or an
alias of one) stops the start, with a message that says to register a class or a
factory: the start itself writes to the log.
`LoggerInterface` is a host entry. Every adapter class that logs takes the
logger by constructor, with no null and no default; only the kernel before its
container exists writes through the framework's `ErrorLogFallbackLogger`.
`Runtime\WpLoggerChainTest`, `Logging\WpSecretRedactionTest`,
`Architecture\LoggerInjectionTest`.

Debug: `kernel.debug` follows `WP_DEBUG === true` and governs the log level
only; before, it was always false. What a response shows follows the display
of errors (`WP_DEBUG_DISPLAY`), read in the request: the `debug` member that
`ApiResponses::errorResponse()` attaches to a 5xx, the raw 5xx message the
exception render listener hands to a renderer, and the router's debug page. A
site with `WP_DEBUG` on and `WP_DEBUG_DISPLAY` off logs at debug level and
answers no detail.

Added: `Security\WpNonceVerifier::TOKEN_ISSUED_ATTRIBUTE`,
`Runtime\WpBootstrap::INNER_LOGGER_ID` and
`Runtime\WpBootstrap::REDACTED_FRAGMENTS` (public constants of `@api`
classes), `Http\WpExceptionRenderer` (`@internal`), `Logging\WpActorResolver`,
`Logging\WpOriginResolver`.

A plugin that decorates `LoggerInterface` with `decorates:` wraps the chain
from outside and receives records before the redaction; replace
`middag.wordpress.logger.inner` instead.

### Consumer impact

The logger is a required constructor argument of these classes. Where
optional arguments came before it, it moves ahead of them. The container
passes its own; code that builds one of them with `new` passes a
`LoggerInterface`:

| Class | Before | Now |
|---|---|---|
| `Admin\AdminRouteRegistrar` | `…, $renderer, WpResponseEmitter $emitter = new WpResponseEmitter(), $fallback, $requests, ?LoggerInterface $logger = null, $authenticator, $end` | `…, $renderer, LoggerInterface $logger, ?WpResponseEmitter $emitter = null, $fallback, $requests, $authenticator, $end` |
| `Http\Routing\PublicRouteRegistrar` | `…, $renderer, WpResponseEmitter $emitter = new WpResponseEmitter(), $requests, ?LoggerInterface $logger = null, $authenticator, $end` | `…, $renderer, LoggerInterface $logger, ?WpResponseEmitter $emitter = null, $requests, $authenticator, $end` |
| `Http\WpRestKernel` | `$kernel, $gate, $reader, $requests, $capabilities = null, $authenticator = null, ?LoggerInterface $logger = null, …` | `$kernel, $gate, $reader, $requests, LoggerInterface $logger, $capabilities = null, $authenticator = null, …` |
| `Http\WpResponseEmitter` | `?LoggerInterface $logger = null, $inAdminShell = false, …` | `LoggerInterface $logger, $inAdminShell = false, …` |
| `Http\Auth\WpAuthenticator` | `?Closure $bearerTokenCheck = null, ?LoggerInterface $logger = null` | `LoggerInterface $logger, ?Closure $bearerTokenCheck = null` |
| `Security\WpCapabilityChecker` | `$map, ?CapabilityDefinitionLocator $definitions = null, ?LoggerInterface $logger = null` | `$map, LoggerInterface $logger, ?CapabilityDefinitionLocator $definitions = null` |
| `Security\WpCallbackGate` | `…, $nonces, ?LoggerInterface $logger = null, $authenticator = null` | `…, $nonces, LoggerInterface $logger, $authenticator = null` |
| `Bus\WpFailureTransportFactory` (`@internal`) | `$wpdb, ?LoggerInterface $logger = null` | `$wpdb, LoggerInterface $logger` |
| `Bus\WpRecurringScheduler` (`@internal`) | `…, $bus, ?LoggerInterface $logger = null` | `…, $bus, LoggerInterface $logger` |
| `Runtime\Loader\WpHookfileLoader` | `$filterName = …, $contentDir = null, $activeTheme = null, LoggerInterface $logger = new NullLogger(), $hookfileName = …` | `LoggerInterface $logger, $filterName = …, $contentDir = null, $activeTheme = null, $hookfileName = …` |

Fatal errors (WP-009, rule 16): the serving plugin's main request registers
the framework's `ShutdownCleanup` and a fatal error guard once per process. A
guest plugin never does. With WordPress's own fatal handler enabled the guard
only logs the framework's line with its reference; with it disabled the
guard answers the framework's 500 envelope or page, with detail only when
`WP_DEBUG_DISPLAY` shows errors. Before, the adapter registered neither.

The `@internal` `WpCronLease`, `WpFailureRoute`, `WpMessengerHooks`,
`WpMessengerTask` and `WpRedelivery` no longer fall back to `error_log()`
outside the redacting chain. Before, a class built without a logger dropped
its records or wrote them unredacted; now every record goes through the chain.

## Access and CSRF guarantees

Each guarantee names the tests that prove it; a test under
`tests/Integration/` runs on a real WordPress and a real database.

- **Login is required by default on every surface.** A route with no
  `#[Auth]` requires login on an admin page, a front route the kernel
  handles and a REST route; only `#[Auth(login: false)]` in the concrete
  controller body makes a route public, and a REST route that requires login
  and declares no capability fails the compile and is refused at
  registration; a REST action is a public instance method.
  `AccessDefaultMatrixTest::everySurfaceRequiresLoginByDefault`,
  `Integration\Http\RestAccessMatrixTest::bothRegistrarsGiveTheSameAnswerForEachDeclaration`,
  `PublicOptOutTest::onlyTheConcreteBodyOptsOut`,
  `PublicOptOutTest::anAncestorTraitOrInheritedOptOutIsIgnored`,
  `Architecture\NoPublicRouteWithoutAttributeTest::onlyTheAttributeMakesARoutePublic`,
  `Http\DependencyInjection\WpAccessPassTest::aLoginOnlyRouteFailsTheCompile`,
  `WpRestKernelRegisterRouteTest::aLoginOnlyRouteIsRefusedWithEveryPortBound`,
  `WpRestKernelRegisterRouteTest::onlyAPublicInstanceMethodIsAnAction`,
  `Http\Routing\PublicRouteRegistrarTest::aLoginOnlyActionIsRefused`,
  `Http\Routing\PublicRouteRegistrarTest::undeclaredRequiresLoginAndOptOutIsPublic`,
  `Security\WpCallbackGateTest::aLoginOnlyRequirementIsRefused`.
- **A public route runs only when its own rewrite rule matched.** The front
  entry acts when `$wp->matched_rule` is the route's rule and the exact key
  of the plugin's query variable names it in the rule's query; a query or
  body variable never selects a route or a capture, Symfony takes the
  captures from the path and the methods, and the kernel runs that route and
  no other of the router. The admin entry never serves a front route.
  `Http\Routing\PublicRouteRegistrarTest::dispatchRequiresTheMatchedRuleAndTheExactQueryVarKey`,
  `Http\Routing\PublicRouteRegistrarTest::aQueryVarCannotForceARoute`,
  `Http\Routing\PublicRouteRegistrarTest::theKernelRunsOnlyTheFrontRouteWordPressMatched`,
  `Http\Routing\PublicRouteRegistrarTest::theAdminEntryNeverServesAFrontRoute`,
  `Integration\Http\PublicRouteIntegrationTest::aQueryVarCannotForceARoute`.
- **A front route answers with its own status.** WordPress sends a status
  line before `template_redirect` (`WP::handle_404()`), so the emitter sends
  its own status line, `header($line, true, $code)`: a refusal is 401, 403,
  405 or 500 on the wire, a login redirect is the framework's 303, and a
  query WordPress reads as a missing page (`?paged=50`) never changes the
  status. WordPress's canonical redirect is skipped for a path that matched
  one of the plugin's rules, so a route path is never answered with a 301
  to the same path with a slash.
  `Integration\Http\FrontStatusOverHttpTest::aGrantedRouteIs200WhateverWordPressSentBefore`,
  `::aRefusalCarriesItsOwnStatusOnTheWire`,
  `::anAnonymousPageRequestIsRedirectedToTheLogin`.
- **A callback outside the kernel runs its body only on a grant.**
  `WpCallbackGate` decides with the kernel's gate; a method outside the
  callback's list is refused before the gate, a GET action link needs the
  nonce of its token id, and `isGranted()` answers false on any refusal or
  failure. `Security\WpCallbackGateTest::aForgedGetToAnAdminPostHandlerDoesNothing`,
  `Security\WpCallbackGateTest::aGetActionLinkNeedsItsNonce`,
  `Integration\Http\WpCallbackGateIntegrationTest::aForgedGetToAnAdminPostHandlerDoesNothing`,
  `Architecture\EntryPointsHoldNoAccessCodeTest::theMainFileUninstallAndActivationHoldNoAccessCode`.
- **The nonce is the host's CSRF token.** An unsafe request needs the nonce
  of `<component>:<tokenId>` on pages and `wp_rest` on REST, from a
  same-origin page of the stored site URL; a failure is 403
  `csrf_token_mismatch` on every surface, and no `XSRF-TOKEN` cookie is sent.
  `Security\WpNonceVerifierTest::aForeignOriginIsRefusedEvenWithAValidToken`,
  `CsrfFailureRendersForbiddenTest::everySurfaceAnswers403CsrfTokenMismatch`,
  `Integration\Http\WpRestKernelAuthorizeTest::csrfRejectedIs403CsrfTokenMismatch`,
  `Http\Security\WpXsrfCookieGuardTest::theCookieIsRemovedFromEveryResponse`,
  `Security\RestNonceTest::aClientCannotClaimStatelessness`.
- **A stateless REST write needs no nonce, and nothing else changes.** A write
  WordPress authenticated with an application password, or with a bearer
  token the plugin's `bearerTokenCheck` confirms, that sends no login cookie
  is accepted without `X-WP-Nonce`; the capability still decides, a browser
  header that names another origin is refused, and a login cookie, an early
  user, an anonymous caller or a page stays cookie-based.
  `Integration\Http\RestStatelessWriteOverHttpTest::anApplicationPasswordWriteNeedsNoNonce`,
  `Integration\Http\RestStatelessWriteOverHttpTest::aBearerThePluginConfirmsWritesWithNoNonce`,
  `Runtime\BearerTokenCheckWiringTest::aBearerThePluginConfirmsIsStatelessAndNeedsNoNonce`,
  `Integration\Http\RestStatelessWriteOverHttpTest::aBrowserHeaderNamingAnotherOriginIsStillRefused`,
  `Integration\Http\RestStatelessWriteOverHttpTest::aLoginCookieWithoutANonceIsRefusedWhateverAuthorizationHeaderComesWithIt`,
  `Integration\Http\RestStatelessWriteOverHttpTest::anyLoginCookieOverHttpOrHttpsMakesAnApplicationPasswordWriteNeedTheNonce`,
  `Integration\Http\RestStatelessWriteOverHttpTest::aSafeMethodWordPressOverridesIntoAWriteNeedsTheNonce`,
  `Integration\Http\RestStatelessWriteOverHttpTest::anApplicationPasswordCountsOnlyWhenWordPressValidatedIt`,
  `Integration\Http\RestStatelessWriteOverHttpTest::aConfirmedBearerIsNeverStatelessWithoutTheCheckOfThePlugin`,
  `Integration\Http\RestStatelessWriteOverHttpTest::anInternalRequestInsideACookieRequestDoesNotBecomeStateless`,
  `Conformance\WpRestPermissionCallbackAgreesWithTheGateTest::aStatelessRequestIsGrantedByBoth`,
  `Security\RestNonceTest::aStatelessRequestStillNeedsTheCapability`.
- **A capability the host cannot evaluate answers 403**, never 200 and never
  500 (S12). `Security\WpCapabilityCheckerTest::anUnmappedKeyIsDenied`,
  `Conformance\UnknownCapabilityDeniesTest::anUnmappedKeyAnswers403`,
  `Integration\Http\WpRestKernelAuthorizeTest::capabilityDeniedIs403Forbidden`,
  `Integration\Http\WpRestKernelAuthorizeTest::anUnlistedHostErrorCodeIsALogged403`.
  An unlisted host error code on an admin or a front request is the
  kernel's 500, logged: `Http\AdminUnlistedHostErrorTest::anUnlistedHostErrorCodeIs500`.
- **Login, capability and CSRF are decided before anything of the action
  runs**: no argument is resolved for a refused caller, so an anonymous body
  that the payload mapper would refuse answers 401, never 422.
  `Integration\Http\RestEntryIntegrationTest::anAnonymousCallerWithAnInvalidBodyGets401Never422`,
  `Admin\AdminPayloadAccessTest::anAnonymousXhrWithAnInvalidBodyGets401Never422`,
  `Integration\Http\WpRestKernelAuthorizeTest::theCallbackIsSideEffectFreeAndRepeatable`.
  The framework's access kit (S15) runs against the compiled gate with admin
  and REST requests, and the REST permission callback and the kernel's
  listener agree on every scenario:
  `Conformance\WpKernelAccessConformanceTest`,
  `Conformance\WpRestAccessConformanceTest`,
  `Conformance\WpRestPermissionCallbackAgreesWithTheGateTest::everyKitScenarioGivesTheSameOutcome`.
  Only the request factory reads the request from the superglobals:
  `Architecture\NoRequestFromGlobalsOutsideTheFactoryTest::onlyTheFactoryReadsSuperglobalsForARequest`.
- **CORS only with `#[Cors]`, the preflight before the gate.** A REST
  route of the kernel sends `Access-Control-*` headers only from its
  `#[Cors]`: WordPress core's own (any `Origin`, with credentials) are removed
  from its responses, a `?_envelope` response included. A response on a path
  of the kernel that no endpoint answered (a 404 in one of its namespaces, a
  refusal of WordPress's authentication before dispatch) carries none, and so
  does the index WordPress serves for one of its namespaces. Its
  preflight answers 204 with the route policy before the gate decides and
  before any action runs, and never lists the route's methods; WordPress's
  own authentication check still runs before it, and the permission
  callback, which has no side effect, still decides the `Allow` header.
  `Integration\Http\RestCorsOverHttpTest::aRouteWithoutCorsSendsNoCorsHeaderToAForeignOrigin`,
  `Integration\Http\RestCorsOverHttpTest::thePreflightOfAProtectedRouteGetsNoCorsHeader`,
  `Integration\Http\RestCorsOverHttpTest::aCorsRouteAnswersOnlyItsOriginsWithItsCredentialsFlag`,
  `Integration\Http\RestCorsOverHttpTest::aRefusalOfTheGateCarriesThePolicyOfTheRoute`,
  `Integration\Http\RestCorsOverHttpTest::anEnvelopedResponseCarriesOnlyThePolicyOfTheRoute`,
  `Integration\Http\RestCorsOverHttpTest::aKernelPathNoEndpointAnsweredGetsNoCorsHeader`,
  `Integration\Http\RestCorsOverHttpTest::theIndexOfANamespaceOfTheKernelGetsNoCorsHeader`,
  `Integration\Http\RestCorsPreflightTest::aPreflightIsAnsweredBeforeAuthenticationWithThePolicyOfTheRoute`.

WordPress-native behaviour that stays on the admin and the callbacks:
`wp-admin/admin.php` calls `auth_redirect()` for a caller who is not logged in,
and the menu ends a caller without the page's menu capability with `wp_die()`
403, both before `admin_init`, so the admin entry never sees them; for a full
render and an XHR alike, they answer as WordPress does. A refusal of the
entry's own gate is a typed 401 or 403 rendered by the kernel's renderer
(JSON for an XHR), never `wp_die()`
(`Admin\AdminXhrRefusalTest::anXhrRefusalIsATypedErrorAndNeverWpDie`).
`WpCallbackGate::enforce()` ends a refused `admin_post_*` or `wp_ajax_*`
handler with `wp_die()`, which picks the format for the request type, because
such a handler has no response to return. A form larger than `post_max_size` is a
413 there, unless the action is `#[Csrf(disabled: true)]`: a callback that asks for
no token receives it with no fields.

WordPress-native behaviour that stays on REST: the REST server matches the route and
answers an `OPTIONS` that is no CORS preflight itself, before any permission
callback, with the route's methods in the body, as the namespace index lists
them (the callback still decides each method of the `Allow` header); it
refuses a body that is not JSON with its own 400 `rest_invalid_json` before
the permission callback; it calls the permission callback more than once per
request; a route of WordPress or of another plugin keeps WordPress's CORS
headers (`rest_send_cors_headers()`); and WordPress serves JSONP
(`?_jsonp=callback`, on while `rest_jsonp_enabled` is) on every route, so any
page can read a public route of the kernel as a script whatever its `#[Cors]`
says. `#[Cors]` restricts which origins a browser lets read a response, not
who can read a public route: a JSONP request carries no `wp_rest` nonce, so a
cookie does not log it in and a route that requires login answers 401. A
plugin that must not expose a public route to JSONP turns it off with
`rest_jsonp_enabled`.


Removed: `Domain\User\UserRepository::currentUserCan()`. No class other than
the framework gate decides login, capability or CSRF (WP-008, rule 1),
`Architecture\NoSecondGateTest::onlyTheFrameworkGateDecidesAccess`. To decide
access, declare `#[Auth]` or go through the gate (FW-020); for an informative
read, call WordPress's `current_user_can()` in the plugin's code.

## Session and flash guarantees

Each guarantee names the tests that prove it; the tests under
`tests/Integration/Http/Session/` run on a real WordPress and a real
database, and the ones that extend `SessionHttpTestCase` go through a
`php -S` server, so the cookies and headers they read are the ones PHP sent.

- **No PHP session.** `WpSessionStorage` implements the framework's
  `HostSessionStorage` over user meta (a logged-in user, keyed by the
  component and the WordPress session token) and a transient (an anonymous
  visitor, keyed by the component and the id of a signed cookie); nothing in
  `src/` calls `session_start()` or reads `$_SESSION`. The framework's session
  kit passes for both kinds of record.
  `Architecture\NoNativeSessionTest::noSourceFileCallsANativeSessionFunction`,
  `Integration\Http\Session\WpSessionStorageConformanceTest`,
  `Integration\Http\Session\WpAnonymousSessionStorageConformanceTest`.
- **WordPress decides whether a session exists.** No request, the CLI,
  WP-Cron, an Action Scheduler run, a request the authenticator calls
  stateless (an Application Password, a confirmed bearer) and a token
  WordPress does not know have no session: a write there throws
  `HostSessionInactiveException`, and the CSRF verifier consults its stateless
  hook only then. No request attribute or header decides.
  `Integration\Http\Session\WpSessionActiveTest::noRequestAttributeDecides`,
  `Integration\Http\Session\WpStatelessEntriesTest::anApplicationPasswordRequestTouchesNoSession`,
  `Runtime\BearerTokenCheckWiringTest::aBearerThePluginConfirmsIsStatelessAndNeedsNoNonce`.
- **The anonymous cookie cannot be forged or downgraded.** Its value is an id
  of 20 random bytes the server issued and an HMAC under `wp_salt('nonce')`
  with a purpose label, compared with `hash_equals()`; a bad value is ignored
  and a new id issued. It is `HttpOnly`, `SameSite=Lax`, and `Secure` when
  `is_ssl()` or the configured home URL is https, whatever the Host or a
  forwarded header says.
  `Integration\Http\Session\WpAnonymousCookieTest::theComparisonIsConstantTime`,
  `Integration\Http\Session\WpAnonymousCookieTest::aForgedHostHeaderNeverLowersSecure`,
  `Integration\Http\Session\WpAnonymousCookieTest::aBadSignatureIsIgnoredAndANewIdIsIssued`.
- **A login rotates the session.** `wp_login` and `set_logged_in_cookie`
  delete the record of the visitor and expire the anonymous cookie, and
  `wp_logout` deletes the row of the session that ended; the anonymous data
  never crosses into the login, so a cookie planted before the login is useless
  after it. A record that the store kept is an error in the log, and the login
  goes on.
  `Integration\Http\Session\WpLoginEndsTheVisitorTest`,
  `Integration\Http\Session\WpSessionFixationTest::aPlantedAnonymousIdIsUselessAfterLogin`,
  `Integration\Http\Session\WpSessionHooksTest::anonymousDataIsNotMigrated`.
- **A session that the store refused is in the log.** `save()` does not
  throw when the database or the object cache did not write or delete the
  record: the log has an error with the cause. An anonymous visitor who emptied
  the session has the cookie expired. One who changed it goes on with another
  record and a new cookie, or keeps the one of before when that is refused too:
  then only the change is lost. The record of a logged-in person, and any record
  after the headers were sent, stays as it was.
  `Integration\Http\Session\WpSessionStoreRefusedTest`,
  `Integration\Http\Session\WpSessionObjectCacheStoppedTest`.
- **The record is bounded JSON.** No PHP serialization is written or read; an
  object or a resource fails `save()`; a record over 64 KiB (8 KiB for an
  anonymous one) fails `save()` and writes nothing.
  `Integration\Http\Session\WpSessionPayloadTest::anObjectIsRefused`,
  `Integration\Http\Session\WpSessionPayloadTest::aRefusedSaveWritesNothing`.
- **Flash and validation errors survive the 303.** The Symfony `FlashBag` is
  the flash, the `flash` prop is a list per level, and a message is consumed
  by the response that shows a page: two `add('success')` in consecutive
  posts reach the next page as `{success: [a, b]}`. The Inertia error bag of a
  failed post is shown once on the next page, logged in and anonymous.
  `Integration\Http\Session\WpFlashTest::twoAddsInConsecutiveRequestsArriveAsOneList`,
  `Integration\Http\Session\WpInertiaValidationRedirectTest::theBagIsShownOnce`.
- **A response that used the session is private**, with exactly one
  `Cache-Control` leaving PHP; the opt-out header of the framework is honoured,
  but a response that carries a fresh anonymous session cookie is never public.
  `Integration\Http\Session\WpSessionCacheControlTest::oneCacheControlHeaderLeavesPhp`,
  `Integration\Http\Session\WpSessionCacheControlTest::aFreshCookieUnderTheOptOutIsNeverPublic`.
- **Two plugins never share a session**: each has its own records, cookie,
  hooks and sweep. `Integration\Runtime\TwoPluginsOneRequestTest::sessionsOfTwoPluginsDoNotMix`,
  `Integration\Runtime\TwoPluginsOneRequestTest::eachPluginHasItsOwnAnonymousCookie`,
  `Integration\Runtime\TwoPluginsOneRequestTest::flashOfOnePluginIsNotConsumedByTheOther`.


A sub-request response (a guest plugin's page or block inside another
plugin's request, a REST batch item, a nested `rest_do_request()`) that used
the plugin's session or embeds a nonce from `WpNonceVerifier::getToken()` is
`private`, `max-age=0`, `must-revalidate`, as the framework does for the main
request; the opt-out header is honoured.
`Runtime\ServingPluginTest::aSubRequestThatEmbedsATokenIsMarkedPrivate`.

Consumer impact: before, such a sub-request response kept its own directives,
`public` or a `max-age` included, and a shared cache could store a page with
one visitor's nonce or session data. A guest route that must stay cacheable
sets the `Symfony-Session-NoAutoCacheControl` header and owns the
consequences. `WpNonceVerifier::getToken()` now marks the request it is given
(`TOKEN_ISSUED_ATTRIBUTE`).

## Messenger guarantees

Each guarantee names the tests that prove it (WP-010); the tests under
`tests/Integration/Bus/` run on a real WordPress with Action Scheduler 3.9.3.

- **No PHP serialization.** The host queue, the WP-Cron fallback and the
  failure table store the JSON of the framework's `CommandSerializer`; no file
  of `src/` calls `serialize()` or `unserialize()`, and the adapter defines no
  retry strategy, attempt counter or stamp of its own: handler retries are
  Symfony's listeners.
  `Architecture\NoOwnRetryOrSerializeTest::busUsesNeitherSerializeNorAHandlerRetry`.
- **The task is a system callback.** It reads the argument its host passes,
  no request input and no current user.
  `Bus\WpMessengerTaskTest::ignoresPoisonedSuperglobals`,
  `Architecture\NoSuperglobalsInBusTest::busReadsNoSuperglobal`.
- **The user of a message.** A transport keeps the id of the
  `UserContextStamp` with its type (42 stays 42, a UUID stays the same string)
  through the queue, the failure table, a retry and a redelivery, and refuses
  an id no transport carries before anything is written. A WordPress user is
  an integer above zero that `get_userdata()` knows; any other id is
  unrecoverable, reaches the failure transport with its stamp, and runs no
  handler.
  `Bus\WpActionSchedulerTransportTest::refusesABadUserId`,
  `Bus\WpUserContextMiddlewareTest::anInvalidUserIsUnrecoverable`,
  `Bus\WpUserContextMiddlewareTest::anUnknownUserIsUnrecoverable`,
  `Integration\Bus\WpMessengerIntegrationTest::aFatalErrorIsRedelivered`.
- **The failure transport is durable and runs a message once.** The adapter's
  is a table of the plugin, checked at compile (`wp-failure://default?table=<name>`, the
  plugin's own `<table prefix>messenger_failures`, never in memory, never a
  WordPress table). The transport the factory builds is the one in the
  failure transport locator that every `messenger:failed:*` command reads,
  and its `get()`, `find()` and `all()` claim each row with one conditional
  update, so two retries of the same id never run its handler twice within
  one claim of `WpFailureTransport::CLAIM_SECONDS` (300 seconds, not renewed
  while the handler runs: keep retried handlers shorter). A retry that fails
  again keeps its delay (`available_at`).
  A plugin may name another failure transport whose factory implements the
  framework's `DurableFailureTransportFactoryInterface`; the compile refuses
  any other.
  `Bus\WpFailureTransportFactoryTest::validatesTheTable`,
  `Bus\DependencyInjection\WpMessengerPassTest::failsForAFailureTransportThatIsNotDurable`,
  `Integration\Bus\WpFailureTransportTest::aClaimedRowIsNotRunByASecondRunner`,
  `Integration\Bus\WpFailureTransportTest::symfonysRetryCommandRunsAMessageAnotherRunnerHoldsOnce`,
  `Integration\Bus\WpFailureTransportTest::aDelayedRetryWaitsForItsTime`,
  `Integration\Bus\MessengerConsoleTest::twoRunnersNeverRunAFailedMessageTwice`,
  `Bus\WpFailureTableTest::aCoreTableNameIsRefused`,
  `Integration\Bus\WpMessengerUninstallerTest::uninstallNeverDropsAWordPressTable`.
- **No message is lost while the plugin can boot.** A plumbing failure, a
  fatal error, a run past the failure period and a failed boot are redelivered
  once (the runner that claims the failed action with one conditional update
  makes the copy; the others make none), after the wait of the retry strategy of
  its transport; WP-Cron messages carry a
  lease and are parked while the plugin is inactive. Delivery is at least
  once. A lost delivery is a failed attempt of its type: after the last one, or
  after `WpPluginOptions::$maxRedeliveries` redeliveries (5 by default) of what no
  strategy counts, it goes to the failure table with an `ErrorDetailsStamp` instead
  of being copied again, and a task that throws on WP-Cron is logged, never
  thrown into `wp-cron.php`. `Integration\Bus\WpRedeliveryTest`,
  `Integration\Bus\WpCronLeaseTest`,
  `Integration\Bus\WpRedeliveryTest::aLostDeliveryHasTheAttemptsOfItsTypeAndNoMore`,
  `Integration\Bus\WpCronLeaseTest::aTaskThatThrowsNeverStopsTheCronRun`.
- **No delivery is dropped.** A malformed delivery, one of a transport the
  plugin no longer declares and one that cannot be decoded are kept verbatim
  in the failure table, with the reason in the `X-Middag-Undecodable` header.
  `Bus\WpMessengerTaskTest::malformedArgumentIsKeptInTheFailureTableAndCompletes`,
  `Bus\WpMessengerTaskTest::undecodableRowIsKeptInTheFailureTableAndCompletes`,
  `Integration\Bus\WpFailureTransportTest::anUndecodableDeliveryIsKeptVerbatim`.
- **The compile fails closed.** A transport whose entry or DSN the compile
  cannot read, or a `#[RecurringCommand]` tag outside the framework's
  catalog, stops the compile; a task built without the compile's transport list
  refuses to build.
  `Bus\DependencyInjection\WpMessengerPassTest::aMissingTopologyFailsTheCompile`,
  `Bus\DependencyInjection\WpMessengerPassTest::aSchemeFromAPlaceholderFailsTheCompile`,
  `Bus\DependencyInjection\WpMessengerPassTest::aRecurringDeclarationWithoutTheCatalogFailsTheCompile`,
  `Bus\WpMessengerTaskTest::aTaskWithoutTheTransportListOfThePassRefusesToBuild`.
- **Each plugin runs only its own work.** Hooks, the Action Scheduler group,
  options, intervals and the failure table derive from the component; the
  uninstall removes only the plugin's.
  `Runtime\TwoPluginsOneRequestTest::eachPluginRunsOnlyItsOwnActions`,
  `Integration\Bus\WpMessengerUninstallerTest::uninstallCleansEverything`.

The host transport (`wp-action-scheduler://default`) pushes each action to a
hook: its `get()` yields nothing, and no Worker polls it. Action Scheduler is
required for a cron expression or a calendar frequency, and the boot fails
naming the command without it; a fixed frequency runs on WP-Cron and must be
60 seconds or more. Deliberate exceptions, with their reasons, are in WP-010.

### Consumer impact

- `JobScheduler`, `JobSchedulerInterface`, `ActionSchedulerDriver` and
  `WpCronDriver` are gone, with no alias: dispatch a command on the bus, and
  declare recurring work with `#[RecurringCommand]`.
- `CronRegistrar` takes a `LoggerInterface` as its third argument and wraps
  each callback in a guard that logs and never rethrows.
- `WpPluginOptions` takes `failureTable: true`, not a name: the failure
  table is `<table prefix>messenger_failures`, read from the `$failureTable`
  property, and needs a schema version of 1 or more and a table prefix of at
  most 23 characters that starts with a letter. Under
  `declare(strict_types=1)` passing a name is a `TypeError`; without it PHP
  coerces a non-empty string to `true`, so the table is still the derived
  one.
- `WpPluginOptions` takes `maxRedeliveries` (1 to 50, 5 by default): the
  redeliveries of what no retry strategy counts, before it goes to the
  failure table: a delivery that does not decode, and one that never began
  because the plugin was inactive or did not boot. The retry strategy of
  the transport counts every other lost delivery.
- `WpMessengerTask` and `WpMessengerHooks` are `@internal`, and the
  constructors of `WpActionSchedulerTransport` and `WpFailureTransport` are
  `@internal`: a plugin declares DSNs, the factories build the transports.
- A transport DSN starts with a literal scheme (`redis://`, `doctrine://`):
  a scheme that comes from a placeholder fails the compile, because the
  scheme tells whether the transport is a host one. A placeholder after the
  scheme is accepted, so a credential stays in the environment
  (`redis://%env(QUEUE_AUTH)%@host`) and out of the dumped container.
- The redelivery cap counts the same on both hosts: the original, then at
  most `maxRedeliveries` redeliveries. On WP-Cron that is one redelivery more
  than before.
- A message that reaches the failure table past the cap, or from a
  transport the plugin no longer declares, carries no delay and no retry
  count, as one Symfony's failure listener sends: `messenger:failed:show`,
  `retry` and `remove` see it at once.
- A command payload carries no secret: it shows in Action Scheduler's admin
  screen. The WP-Cron fallback is best effort under concurrency; a site with
  real queue traffic loads Action Scheduler (WP-010, Deliberate exceptions).
- The failure table keeps the content of each failed message until somebody
  retries or removes it: the library runs no retention over it. A payload
  carries ids, never personal data or a secret; the plugin sets the retention
  of the table, and includes the table in its eraser when a payload identifies
  a person.
- With `-vv`, `messenger:failed:retry` and `messenger:failed:show` write the
  fields of the message as they are.
- A message is sent with the fact it is about, in the same transaction, and its
  handler ends with no effect when the fact is not there (WP-010, Deliberate
  exceptions).
- A plugin with an async transport declares a `wp-failure://` failure
  transport on that table; the compile fails otherwise.
- `WpFailureTable`, `WpFailureTransport`, its factory and
  the uninstall refuse any failure table name that does not end
  with `messenger_failures`, so none of them creates, reads or drops a
  WordPress table such as `options` or `users`.
- A stamped user that is not an integer id goes to the failure transport
  unhandled.
- `woocommerce/action-scheduler` is suggested, never required.
- A retry from the failure table runs one handler per claim of 300 seconds;
  a retried handler that runs longer can be run again by a second retry.
- A message is JSON of at most 7680 characters, not 8000: a redelivery copy
  adds up to 320. A larger message is refused at send.
- A redelivered Action Scheduler action is canceled with its logs and a line
  naming its copy, no longer deleted; Action Scheduler's cleaner removes it
  with its retention.
- A plugin with a failure table gets the failure table check in its boot
  report and `doctor` with no check to declare
  (`WpKernel::diagnosticChecks()`).
- A retry from the failure table that fails again with an unrecoverable
  exception deletes the message (Symfony does not send a message back to the
  failure transport it came from). One that fails with a recoverable
  exception goes back to the table without its delay, so a retry of every
  message can run it again at once, up to `max_retries`.
- Two plugins share a failure table only when they share a table prefix;
  the uninstall drops the plugin's own by its derived name.
- On a site where a `rewrite_rules_array` filter strips a plugin's public
  routes, the first request after the upgrade flushes the rewrite rules once
  (soft) more: the recorded hash of the stored rules is now taken over JSON,
  not `serialize()`, so it no longer matches.

## Database

The `wpdb` adapter treats the table and every record or condition key as
untrusted input. `WpdbConnectionAdapter` refuses, with
`InvalidArgumentException` and before any query, a table or column identifier
that does not match `[A-Za-z_][A-Za-z0-9_]*` (for `insert()`, `update()`,
`delete()`, `find()` and `findAll()`). It never escapes a bad name into a
query. A checked name is quoted: through `WpdbSqlDialect::quoteIdentifier()`
in the SQL `find()` and `findAll()` write, and by `$wpdb` itself in
`insert()`, `update()` and `delete()`. `WpdbSqlDialect::upsertClause()` refuses
a column that is not a bare name in either list and quotes each one. `delete()` with empty conditions is refused with
`Middag\Framework\Exception\MiddagPersistenceException`. The tests are
`WpdbIdentifierValidationTest` and `WpdbDeleteRefusesEmptyConditionsTest`.

`WpdbConnectionAdapter::execute()` returns the number of rows the statement
affected, read from the mysqli connection of `$wpdb`: 0 when no row matched or
changed, and 0 for DDL, whose `true` from `$wpdb->query()` is 0 even when the
server counted the rows a copying `ALTER TABLE` or a `CREATE TABLE ... SELECT`
copied. DDL is told by its first keyword (`CREATE`, `ALTER`,
`TRUNCATE`, `DROP` or `RENAME`) after whitespace, comments and executable
comment markers, so DDL that wpdb answers with a number is 0 too. It passes the framework's connection and dialect kit
on MySQL 8.0 and 8.4 and MariaDB 10.11 and 11.4. MySQL and MariaDB count
changed rows: an `UPDATE` that writes the values a row already holds affects
0 rows. A site that sets `MYSQLI_CLIENT_FOUND_ROWS` in the `MYSQL_CLIENT_FLAGS`
constant gets the matched rows instead; the adapter passes that through as a
host configuration limit (mysqli exposes no client flag to detect it). A
guarded claim (`UPDATE ... WHERE ... IS NULL`) and `updateOrInsert()` work in
both modes; code that reads an `UPDATE` count of 0 as "the row already held
these values" does not, on such a site. The tests are
`WpdbConnectionDialectConformanceTest` and `WpdbAffectedRowsIntegrationTest`.

SQL given to `execute()`, `fetch()`, `fetchAll()` and `cursor()` (and so
`find()` and `findAll()`), with or without parameters, is refused with
`WordPressDatabaseException` before `$wpdb` is called when it holds, outside
its literals and comments, `SET STATEMENT` or a statement-level `SET` that
changes the connection charset (`SET NAMES`, `SET CHARACTER SET`,
`SET CHARSET`, or `character_set_client`, `character_set_connection`,
`character_set_results` or `collation_connection` assigned in any scope,
the name bare, backticked or double-quoted, as `ANSI_QUOTES` reads it;
a byte above 0x7F between the tokens counts as whitespace, as latin1 reads
0xA0). Both change how the server reads the next bound value without telling
mysqli, which escapes it. The charset is changed with `$wpdb->set_charset()`
or `DB_CHARSET`, which go through `mysqli_set_charset()`. A raw
`$wpdb->query()` outside the adapter, a `PREPARE` of such text, MariaDB's
`EXECUTE IMMEDIATE 'SET NAMES gbk'` (one query) and a stored routine or
trigger body (`CREATE PROCEDURE p() SET NAMES gbk`, whose `CALL` leaves
`character_set_results` changed) are host limits the adapter cannot see. The
list after a statement-level `SET` is read to the end of the SQL, so a `;`
inside an executable comment the server skips (`SET @a = 1 /*M!999999 ;*/,
NAMES gbk`) does not end it. The tests are
`WpdbSetStatementTest` and `WpdbCharsetChangeTest`.

## Outgoing HTTP (S11)

The container binds Symfony's `HttpClientInterface` (and the framework the
PSR-18 `ClientInterface` over it) to the framework's `GuardedHttpClient`
with the WordPress destination guard, built at run time by
`Http\Client\WpHttpClientFactory`, so the dump holds the call and no option.
The options come from `Http\Client\WpHttpOptions` (`@internal`): the CA bundle
WordPress ships, `https_ssl_verify`, WordPress's 5-second timeout and 5
redirects, and the proxy of `WP_PROXY_HOST`, `WP_PROXY_PORT`,
`WP_PROXY_USERNAME`, `WP_PROXY_PASSWORD` and `WP_PROXY_BYPASS_HOSTS`; without
a WordPress proxy the environment's proxy variables are not read.

Before the first request and before every redirect hop the guard asks
`wp_http_validate_url()` (scheme http or https, no user info, a port of
`http_allowed_safe_ports`, no local IPv4 address, no IPv6 literal), then
`WP_Http::block_request()` (`WP_HTTP_BLOCK_EXTERNAL`, `WP_ACCESSIBLE_HOSTS`,
`block_local_requests`), then checks every A and AAAA address of the host
against the framework's public ranges, which refuse loopback, private,
link-local and cloud-metadata addresses, CGNAT, multicast, reserved and
documentation ranges, `::1`, `fc00::/7`, `fe80::/10` and every IPv6 form that
embeds an IPv4 address. The address it checked is the one the connection
uses (the `resolve` pin), so a DNS answer given after the check is never
connected to, and the address the transport reports is checked again. With a
proxy the destination is checked the same way and only the proxy's own
addresses are accepted as the connected one; a client and a guard that
disagree fail closed. The proxy is only the site's: a `proxy`, `no_proxy` or
`bindto` option of the caller, or an `extra.curl` option that picks another
address, proxy, socket, resolver or URL, in a request or in `withOptions()`,
is refused before any connection, because the guarded client would accept the address of any
proxy it is given. `http_request_host_is_external` is the one switch, as
for any WordPress request; WordPress core uses it to allow the site's own
host and the `allowed_redirect_hosts`. A host it allows skips the address
check. The link-local ranges and the known cloud metadata and host-agent
addresses stay refused for every host, allowed or not: `169.254.0.0/16` and `fe80::/10`; `fd00:ec2::254` and `fd00:ec2::23` (AWS over IPv6); `100.100.100.200` (Alibaba Cloud); `192.0.0.192` and `fd00:c1::a9fe:a9fe` (Oracle Cloud); `fd20:ce::254` (GCP over IPv6); `fd00:42::42` (Scaleway over IPv6); `168.63.129.16` (Azure's WireServer, outside every private range); each IPv4 one also in its IPv4-mapped, IPv4-compatible and NAT64 forms. An
address with a zone id (`fe80::1%eth0`) is judged without it, and one that
cannot be parsed is refused. A cloud whose metadata service has another
address is not covered: block it at the proxy or the network. No option,
constant or other filter turns the guard off.

The proof runs on a real WordPress with real curl, with no WordPress
function stubbed: `WpDestinationGuardRangesTest`, `WpDestinationGuardPinTest`
(pin on every hop, rebinding, a redirect to a private address refused, and
one to `file`, `gopher`, `ftp` or `dict` returned unfollowed), `WpDestinationGuardAssertConnectedTest`,
`WpDestinationGuardProxyTest`, `WpDestinationGuardBlockRequestTest`,
`WpDestinationGuardValidateUrlTest`, `WpDestinationGuardSiteHostTest`,
`WpDestinationGuardNoSwitchTest`, `WpHttpFailureRulesTest` and
`WpHttpOptionsTest` under `tests/Integration/Http/Client`, and the framework's
decorator kit (`WpHttpClientDecoratorConformanceTest`).

Deviations from Symfony and from `WP_Http`: the client is Symfony's, so
`pre_http_request`, `http_request_args`, `http_response` and
`pre_http_send_through_proxy` do not fire (a test uses `MockHttpClient`);
`https_ssl_verify` is applied once per client, with an empty URL; an IPv6
literal URL is refused because `wp_http_validate_url()` refuses it.

## Cache

`cache.app` is a `Cache\WpObjectCacheAdapter` over the plugin's cache group.
The backend is chosen once per pool and per installation: the object cache
when a persistent drop-in is loaded, transients otherwise, never the
per-request object cache. `clear()` bumps a namespace version, lists no
key and never flushes a group: the old entries go when they expire. A clearing that the
object cache or the database refused answers `false`, with the cause in the log, and stops no
other one while the database answers. Until it is
done again the old value may be read, at most until it expires. PSR-16 is Symfony's `Psr16Cache` over the pool. The
framework's cache kit runs on both backends and on the transient backend of
a real WordPress (`WpObjectCacheAdapterConformanceTest`,
`WpTransientCacheAdapterConformanceTest`,
`WpTransientCacheAdapterOnWordPressTest`). `Support\CacheSupport` and
`Support\TransientSupport` stay as host seams of the support layer.

## Protected store

The `FilesystemInterface` of a plugin is `Filesystem\WpPrivateFilesystem`,
in `<uploads basedir>/middaglib-private/<plugin-slug>-<segment>` or in the
directory the plugin passes as `WpPluginOptions::$privateDirectory`. The
segment is 128 random bits the site draws once and keeps in the option
`middaglib_private_store_segment` (never autoloaded, never part of a URL),
so the URL of a stored file cannot be derived from the public plugin slug;
the `middaglib-private` directory holds the deny files too, so it lists no
store. It has the controls
of the container dump: the directory holds an `index.php`, an `.htaccess`
and a `web.config` that deny every request; directories are `0750` and files
`0640`; a symbolic link anywhere in the store, a directory the group can
write or others can access, a file the group or others can write, and a
directory or file another user owns are refused; the store is never in a
plugins directory, the plugin's own directory or a system temporary
directory, and never falls back to one. A path with a `..` segment, a NUL
byte, a segment that starts with a dot, or a segment named `web.config` or
`index.php` is refused, so no write lifts a deny file. A segment that ends
with a space or a dot or holds a colon is refused too: Windows would trim it
or read it as a stream into another name (`a.php ` or `a.php::$DATA` writes
`a.php`). A name is stored only when it has an extension and every
extension of every segment, in any position (`a.php.txt` and
`page.html.gz`, which Apache's `mod_mime` also maps), is on the inert list
`txt`, `csv`, `json`, `pdf`, `png`, `jpg`, `jpeg`, `gif`, `zip`, `tar`, `gz` and `bin`. The stock types of Apache (its `mime.types`, and
`AddType application/x-gzip .gz` in its stock `httpd.conf`), of Debian and
Ubuntu Apache (`/etc/mime.types` of `media-types`, and `mime.conf`), nginx and IIS
map each of them to text, an image, a PDF, an archive or
`application/octet-stream`, which a browser never renders as a page of the
site, and to no handler. `log` is not on the list: the `/etc/mime.types` of
Debian and Ubuntu has no entry for it, so their Apache sends a `.log` with
no Content-Type. A name without an extension and every other
extension are refused: Apache sends no Content-Type for a name it cannot
map, which the browser sniffs as HTML; it sends `application/*+xml` for
`xslt`, `rdf`, `atom`, `mathml`, `wsdl`, `kml` and the like, whose XHTML
elements run script; and a site may map `php`, `phtml`, `phar`, `cgi`,
`shtml`, `asp`, `pl`, `py`, `jsp` or any other extension to a handler. So a
server that skips the deny rule has no script to run and no same-origin
page to serve. Where the server reads them and has the module, the deny
files also send `X-Content-Type-Options: nosniff` and
`Content-Disposition: attachment` (the `.htaccess` under `IfModule
mod_headers.c`, the `web.config` through `customHeaders`), so a file served
anyway is a download of its declared type.

The store gives no confidentiality or integrity beyond the web server's
denial and the file modes: nothing is encrypted and nothing carries a MAC.
Any local user or process that can read or write the directory, and a web
server that ignores the deny rules, sees or changes the files as they are.
Encrypt a secret (and authenticate it, for example with libsodium's
`sodium_crypto_secretbox()`) before you write it. Apache reads the `.htaccess` only when the
uploads directory allows `AllowOverride AuthConfig` (or `All`); with
`AllowOverride None` it serves a stored file (the inert list above keeps it
from being a script or a page), so add a server-level
`<Directory>` with `Require all denied` for the store, or set
`privateDirectory` outside the web root. The header lines need
`AllowOverride FileInfo` too: with `AuthConfig` alone Apache answers 500
instead of 403, and still serves no file. Nginx reads no deny file, so add
this rule to the site's `server` block:

```nginx
location ~* /wp-content/uploads/middaglib-private/ {
    deny all;
    return 403;
}
```

Uninstall keeps the store: the files are the plugin's data, so a plugin
that keeps nothing after uninstall deletes them in `onUninstall()` through
the store's own `delete()`, path by path. The segment option is shared by
every plugin of the site and stays.

The tests are `WpPrivateFilesystemTest` and the framework's filesystem kit
(`WpFilesystemConformanceTest`).

`write()` refuses a path that already has a file, with
`MiddagConflictException`, unless the call passes `replace: true`. The disk
decides, with a hard link, so of two writes of one path at the same instant
exactly one is kept. Where no hard link can be made, the write throws
`UnsafeStoreException` (`store_not_in_one_step`), unless the store was built
with `acceptNotInOneStep: true`. A file exists whole or does not exist. A folder
that accepts no new file is refused with the same exception (`store_not_whole`),
unless the store was built with `acceptNotWhole: true`: the write then goes into
the file that is there, and one that stops halfway leaves half of it. What was
written is compared with what was given, and `ContentsChangedException` says that
it differs; `compareAfterWrite: false` turns that off.
`open()` gives the size and the content in pieces.

## Plugin schema test case

`Database\Schema\Conformance\PluginSchemaConformanceTestCase` (`@api`)
checks a plugin's schema classes against the columns its domain uses, on a
real database: every table and column is declared, installing creates every
table under the site and plugin prefixes with its columns and keys, a
second `dbDelta()` reports no change, a new column is added by the upgrade,
a type change is refused with the column named, and two prefixes never
touch each other. A plugin extends it in its integration suite. It imports
PHPUnit, which that suite installs.

## Shortcode output

A shortcode registered by the adapter, through
`Middag\WordPress\Support\ShortcodeSupport::add()` or a
`Middag\WordPress\Definition\ShortcodeDefinition` passed to
`DefinitionRegistrar`, has its output filtered with `wp_kses_post()` (the
`SanitizeSupport::ksesPost()` seam) before WordPress injects it. A handler
marked with the framework's `Middag\Framework\Shared\Attribute\TrustedOutput`
attribute is registered unchanged: on a closure or function, on an invokable
class or its `__invoke()`, or on the method of a method callable. A handler
whose marking cannot be read is sanitized. This default is part of the 2.x
contract: turning it off would be a MAJOR change.

## Depending on `middag-io/wordpress` safely

- Depend only on `@api` types. If you need behaviour exposed only by an
  `@internal` symbol, open an issue to have it promoted rather than reaching in.
- **Support starts at `2.0.0`:** require `middag-io/wordpress` with `^2.0`, or with the
  MINOR whose features you use.
- The dependency direction only points downward: the adapter depends on the OSS
  framework's published `@api` and never imports the proprietary layer.

## The public surface

Every type tagged `@api` in `src/`, by namespace.

### Admin

- `Middag\WordPress\Admin\AdminPageFallbackInterface`
- `Middag\WordPress\Admin\AdminRouteRegistrar`
- `Middag\WordPress\Admin\MenuPage`
- `Middag\WordPress\Admin\SubMenuPage`

### Bus

- `Middag\WordPress\Bus\ActionSchedulerRequirement`
- `Middag\WordPress\Bus\MessengerCommandRegistrar`
- `Middag\WordPress\Bus\MessengerConsole`
- `Middag\WordPress\Bus\WpActionSchedulerTransport`
- `Middag\WordPress\Bus\WpFailureTable`
- `Middag\WordPress\Bus\WpFailureTransport`
- `Middag\WordPress\Bus\WpHostEventBridge`
- `Middag\WordPress\Bus\WpRecurringProjection`
- `Middag\WordPress\Bus\WpScheduleTarget`
- `Middag\WordPress\Bus\WpScheduledCommand`
- `Middag\WordPress\Bus\WpUserContext`

### Cache

- `Middag\WordPress\Cache\WpObjectCacheAdapter`

### Config

- `Middag\WordPress\Config\WpConfigResolver`

### Cron

- `Middag\WordPress\Cron\CronRegistrar`
- `Middag\WordPress\Cron\Enum\CronInterval`

### Database

- `Middag\WordPress\Database\Schema\Conformance\PluginSchemaConformanceTestCase`
- `Middag\WordPress\Database\Schema\WpDbDeltaSchemaBuilderAdapter`
- `Middag\WordPress\Database\Schema\WpMigrationRunner`
- `Middag\WordPress\Database\Schema\WpSchemaUpgradeRunningException`
- `Middag\WordPress\Database\Schema\WpSchemaUpgrader`
- `Middag\WordPress\Database\WpTableNames`
- `Middag\WordPress\Database\WpdbConnectionAdapter`
- `Middag\WordPress\Database\WpdbSqlDialect`
- `Middag\WordPress\Database\WpTransactionManager`

### Definition

- `Middag\WordPress\Definition\CronScheduleDefinition`
- `Middag\WordPress\Definition\DefinitionRegistrar`
- `Middag\WordPress\Definition\PostTypeDefinition`
- `Middag\WordPress\Definition\ShortcodeDefinition`
- `Middag\WordPress\Definition\TaxonomyDefinition`

### Diagnostics

- `Middag\WordPress\Diagnostics\BootReport`
- `Middag\WordPress\Diagnostics\CallbackCheck`
- `Middag\WordPress\Diagnostics\CheckResult`
- `Middag\WordPress\Diagnostics\Contract\DiagnosticCheckInterface`
- `Middag\WordPress\Diagnostics\DiagnosticsRegistry`
- `Middag\WordPress\Diagnostics\DoctorCommand`
- `Middag\WordPress\Diagnostics\DoctorCommandRegistrar`
- `Middag\WordPress\Diagnostics\Enum\CheckScope`
- `Middag\WordPress\Diagnostics\Enum\CheckStatus`
- `Middag\WordPress\Diagnostics\PackageProbe`
- `Middag\WordPress\Diagnostics\PackageReport`

### Domain

- `Middag\WordPress\Domain\Post\PostMetaRepository`
- `Middag\WordPress\Domain\Post\PostRepository`
- `Middag\WordPress\Domain\User\UserMeta`
- `Middag\WordPress\Domain\User\UserRepository`
- `Middag\WordPress\Domain\WooCommerce\WooCommerceAvailability`

### Exception

- `Middag\WordPress\Exception\KernelBootException`
- `Middag\WordPress\Exception\SettingsRenderException`
- `Middag\WordPress\Exception\WordPressAdapterException`
- `Middag\WordPress\Exception\WordPressConfigurationException`
- `Middag\WordPress\Exception\WordPressDatabaseException`
- `Middag\WordPress\Exception\WpOuterTransactionEndedException`
- `Middag\WordPress\Exception\WpSessionPayloadException`
- `Middag\WordPress\Exception\WpTransactionOpenException`
- `Middag\WordPress\Exception\WpTransportException`

### Filesystem

- `Middag\WordPress\Filesystem\WpPrivateFilesystem`

### Http

- `Middag\WordPress\Http\Auth\WpAuthenticator`
- `Middag\WordPress\Http\Contract\RestControllerInterface`
- `Middag\WordPress\Http\Contract\RouterInterface`
- `Middag\WordPress\Http\Controller\AbstractWpController`
- `Middag\WordPress\Http\Controller\AbstractWpRestController`
- `Middag\WordPress\Http\Inertia\InertiaAdapter`
- `Middag\WordPress\Http\Response\RestResponse`
- `Middag\WordPress\Http\Routing\PublicRouteRegistrar`
- `Middag\WordPress\Http\Routing\RestRoute`
- `Middag\WordPress\Http\Routing\RestRouteAttributeRegistrar`
- `Middag\WordPress\Http\Routing\RestRouteRegistrar`
- `Middag\WordPress\Http\Routing\WpRouteAccessReport`
- `Middag\WordPress\Http\Routing\WpRouter`
- `Middag\WordPress\Http\Session\WpSessionStorage`
- `Middag\WordPress\Http\WpRequestFactory`
- `Middag\WordPress\Http\WpResponseEmitter`
- `Middag\WordPress\Http\WpRestKernel`
- `Middag\WordPress\Http\WpSurface`

### Logging

- `Middag\WordPress\Logging\WpActorResolver`
- `Middag\WordPress\Logging\WpErrorLogLogger`
- `Middag\WordPress\Logging\WpOriginResolver`

### Mail

- `Middag\WordPress\Mail\EmailTemplateBuilder`

### Persistence

- `Middag\WordPress\Persistence\PostQueryBuilder`
- `Middag\WordPress\Persistence\Query\WpdbConditionCompiler`
- `Middag\WordPress\Persistence\VersionTracker`

### Privacy

- `Middag\WordPress\Privacy\Contract\PersonalDataProviderInterface`
- `Middag\WordPress\Privacy\PrivacyRegistrar`

### Runtime

- `Middag\WordPress\Runtime\Contract\PluginUninstallInterface`
- `Middag\WordPress\Runtime\Loader\WpHookfileLoader`
- `Middag\WordPress\Runtime\WpBootstrap`
- `Middag\WordPress\Runtime\WpComponentContext`
- `Middag\WordPress\Runtime\WpComponentNameResolver`
- `Middag\WordPress\Runtime\WpContainerCache`
- `Middag\WordPress\Runtime\WpDebug`
- `Middag\WordPress\Runtime\WpFacadeLoader`
- `Middag\WordPress\Runtime\WpKernel`
- `Middag\WordPress\Runtime\WpPluginOptions`

### Security

- `Middag\WordPress\Security\CapabilityRegistrar`
- `Middag\WordPress\Security\Enum\CapabilityEnumInterface`
- `Middag\WordPress\Security\Enum\WooCommerceCapability`
- `Middag\WordPress\Security\Enum\WpCapability`
- `Middag\WordPress\Security\WpCallbackGate`
- `Middag\WordPress\Security\WpCapabilityChecker`
- `Middag\WordPress\Security\WpCapabilityMap`
- `Middag\WordPress\Security\WpNonceVerifier`

### Settings

- `Middag\WordPress\Settings\Enum\FieldType`
- `Middag\WordPress\Settings\Field`
- `Middag\WordPress\Settings\FieldRenderer`
- `Middag\WordPress\Settings\Section`
- `Middag\WordPress\Settings\SettingsPageRegistrar`
- `Middag\WordPress\Settings\Tab`

`SettingsPageRegistrar` is built by the library in the plugin's container (`Kernel::get(SettingsPageRegistrar::class)`) with the capability map and the callback gate. `register(string $page, string $optionGroup, array $tabs, string $capabilityKey)` and `addPage(string $parentSlug, string $page, string $pageTitle, string $menuTitle, string $capabilityKey, object|string $controller, string $action, callable $render)` take a capability key of the map with no default (WP-008, rule 23). `register()` refuses WordPress's own option groups, listed in the public constant `SettingsPageRegistrar::WORDPRESS_OPTION_GROUPS`, with a `LogicException`, and so it refuses a field named after an option of WordPress (`WORDPRESS_OPTIONS`, `WORDPRESS_PROTECTED_OPTIONS`, any name that ends with `user_roles`) or after an option another group registered, before it stages anything. The `SettingsRegistrar` it stages settings through is `@internal` and defaults to a fresh instance, so consumers never name it. Do not pass one from outside the package.

### Support

- `Middag\WordPress\Support\AdminSupport`
- `Middag\WordPress\Support\CacheSupport`
- `Middag\WordPress\Support\GlobalsSupport`
- `Middag\WordPress\Support\HookSupport`
- `Middag\WordPress\Support\MetaSupport`
- `Middag\WordPress\Support\OptionSupport`
- `Middag\WordPress\Support\PostTypeSupport`
- `Middag\WordPress\Support\ShortcodeSupport`
- `Middag\WordPress\Support\TransientSupport`
- `Middag\WordPress\Support\UploadSupport`

### Translation

- `Middag\WordPress\Translation\WpTranslator`
