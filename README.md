# middag-io/wordpress

[![CI](https://github.com/middag-io/middag-php-wordpress/actions/workflows/ci.yml/badge.svg)](https://github.com/middag-io/middag-php-wordpress/actions/workflows/ci.yml) [![License: Apache 2.0](https://img.shields.io/badge/License-Apache_2.0-blue.svg)](https://opensource.org/licenses/Apache-2.0) [![PHP](https://img.shields.io/badge/php-%5E8.3-777BB4.svg)](https://www.php.net/)

MIDDAG WordPress adapter — persistence, three routing surfaces (REST / admin /
public rewrite), hooks, a Messenger transport over Action Scheduler and WP-Cron,
Inertia frontend, and email implementations of the
[`middag-io/framework`](https://github.com/middag-io/middag-php-framework)
contracts for WordPress.

**Documentation:** [Reference — WordPress Adapter](https://docs.middag.dev/framework/reference/adapters/wordpress/)
on docs.middag.dev.

## What this package is

`middag-io/wordpress` is the WordPress host adapter for the MIDDAG framework. It
provides the WordPress-side implementations of the framework's adapter contracts:
`$wpdb` connection and SQL dialect, REST controllers, hooks, a Symfony Messenger
transport over Action Scheduler with a WP-Cron fallback, a durable failure
transport, recurring commands, config and user context, translation, Inertia
frontend glue, `wp_mail` email, an outgoing HTTP client guarded against private
destinations (the framework's guarded client with a WordPress destination
guard), a cache pool over the object cache or transients, a protected file
store, transaction boundaries, and native post/user persistence.

It binds the framework to a WordPress site. A WordPress plugin provides the
composition root that wires it in.

### Works like Symfony

The framework under this adapter is Symfony, and a Symfony name keeps the
Symfony behaviour here too: `#[Route]` and its arguments, `#[MapRequestPayload]`,
the validator and its constraints, `UrlGeneratorInterface` and its exceptions.

What changes is what WordPress takes over: it matches the REST and rewrite
surfaces, decides the user, runs the queue on Action Scheduler and sends the
response through its own output stack. Every consequence of that is written
down, with the reason, in **[Works like Symfony](docs/works-like-symfony.md)** —
a REST mismatch answering `404` and not `405`, login required by default on
every surface, the nonce on cookie-authenticated REST calls, the response status
winning over WordPress's, and the container dumped per plugin and per site. A
difference that is not on that page is a bug.

The framework's own page covers everything that is not WordPress's doing:
[middag-io/framework, Works like Symfony](https://github.com/middag-io/middag-php-framework/blob/main/docs/works-like-symfony.md).

### What it does not include

- No plugin features or governed domain capabilities (item storage, query
  engine, audit and activity feeds, payments, CRM and similar).
- No dependency on a MIDDAG package other than the OSS `middag-io/framework`
  and `middag-io/ui`. The `AdapterPluginIsolationTest` guard test (part of
  `composer test`) allows only the OSS MIDDAG namespaces in `src/`.
- No bearer-token or JWT code: a token plugin authenticates the request through
  WordPress's `determine_current_user`, and a plugin that accepts its bearer
  tokens confirms them with the `bearerTokenCheck` closure of
  `WpPluginOptions`, which returns the id of the user the token authenticated
  (or null) and which the kernel hands to `WpAuthenticator` at run time. A
  token confirms the request only when that user is the current user.
- No bundled WordPress plugin. You wire the adapter into your own plugin.

## Requirements

| Item | Supported |
|---|---|
| PHP | `^8.3`: 8.3 to 8.6, with `ext-json` |
| Symfony | `^7.4 \|\| ^8.1` for every Symfony component it requires. PHP 8.3 resolves Symfony 7.4; PHP 8.4 to 8.6 can resolve 8.x |
| `middag-io/framework` | `^2.0.0-rc.16` during the 2.0 release candidates, `^2.0` from 2.0.0 (it brings `middag-io/ui`) |
| WordPress | 7.0, 7.1 and 7.2: the latest major and the ones before it that did not leave yet. A major leaves 6 months after the new major ships; a courtesy backport by WordPress does not extend that. Within the PHP versions each one supports |
| Database | MySQL 8.0 and 8.4, MariaDB 10.11 and 11.4 (the LTS series of each), as `$wpdb` reaches them |

CI runs the test suite on PHP 8.3 to 8.6 with the platform pinned to PHP 8.3.0
(the `locked` cells), a `highest` job on PHP 8.4, 8.5 and 8.6 that asserts the
Symfony 8 major, a `lowest` job on PHP 8.3 that resolves the lowest version of
every dependency and asserts the Symfony 7.4 floor, PHPStan
read as PHP 8.3 (the floor) and as PHP 8.6 (the ceiling), PHPStan
against the WordPress 7.0, 7.1 and 7.2 stubs, and the integration suite against a
real WordPress 7.0, 7.1 and 7.2 (the newest patch release of each) on MySQL 8.0 and
8.4 and on MariaDB 10.11 and 11.4.
The platform rules are on
[Platform](https://docs.middag.dev/libraries/reference/platform).

## Installation

```bash
composer require middag-io/wordpress
```

This pulls `middag-io/framework` automatically, which in turn pulls
[`middag-io/ui`](https://github.com/middag-io/middag-php-ui) — the framework's
frontend toolkit that backs this adapter's Inertia frontend glue.

## Host integration

A WordPress plugin declares one kernel class,
`final class Kernel extends \Middag\WordPress\Runtime\WpKernel`, and returns
its values from `plugin()` as a `WpPluginOptions` (plugin file, component
name, table prefix, schema version, capability map). The main file calls
`Kernel::init()` on `plugins_loaded` and registers `Kernel::activate()` and
`Kernel::deactivate()` with WordPress; `uninstall.php` calls
`Kernel::uninstall()`. The base kernel keeps one instance per plugin class,
so two plugins built on the adapter never share a kernel or a container in one
request. Activation never boots: it upgrades the schema with plain objects and
runs your static `onActivate()`. See
[WP-011](docs/decisions/WP-011-runtime-container-events-and-facades.md).

**Hook the entries.** The kernel's `wire()` registers the entry hooks.
`PublicRouteRegistrar::register()` on `init` adds the rewrite rules and the
query variable and hooks nothing else, so the only front dispatcher is
`Kernel::handle()` on `template_redirect`. On `admin_init` the same
`Kernel::handle()` runs the admin early entry. Without these hooks no front
route and no admin page is served:

```php
protected function wire(): void
{
    $this->on('init', static function (): void {
        $front = static::get(PublicRouteRegistrar::class);
        $front->addRoute('order', '/orders/{id}', OrderPageController::class, 'show', ['id' => '\d+'], ['GET']);
        $front->register();
    }, 5);
    $this->on('admin_menu', static function (): void {
        static::get(WpRouter::class)->scanAnnotations(static::container(), OrdersAdminController::class);
        static::get(AdminRouteRegistrar::class)->register(
            new MenuPage('Orders', 'Orders', 'orders.view', routeBase: '/orders'),
            [new SubMenuPage('reports', 'Reports', 'Reports', '/orders/reports', 'orders.report')],
        );
    });
    $this->on('admin_init', static fn () => static::handle());          // admin entry
    $this->on('template_redirect', static fn () => static::handle());   // front entry
}
```

**The admin entry** ([WP-007](docs/decisions/WP-007-http-entry-and-emission.md),
[WP-008](docs/decisions/WP-008-rest-authorization-and-public-routes.md) rule 23).
The library registers `AdminRouteRegistrar` on the plugin's `http_kernel` and
its access gate; the post-compile access check refuses a container that points
it elsewhere. Each page carries a domain capability key of the plugin's
`WpCapabilityMap` (a sub-page with a null key uses the main page's); the menu
receives the mapped WordPress capability, and an unmapped key is a
`LogicException` at registration. The admin page's routes are the routes of
`WpRouter`, the collection the kernel itself matches, so a routed controller
must be a service the container passed to `scanAnnotations()` has (list it in
`hostEntries()` to read it from `static::container()`).

- `handleEarlyRequest()` acts only on `admin.php` with a page slug this plugin
  registered, never in `admin-post.php` or `admin-ajax.php`, and handles the
  request once. The request's path is the `route` query value, or the page's
  route base.
- A route belongs to its page: a page owns its route base and the paths below
  it on a segment boundary, and the longest route base decides (a main page on
  `/` does not own a sub-page's routes). A route or a path outside the requested
  page's route base answers 404, before the gate, alike whether a route exists
  there or not; the fallback serves only its own page's paths. Two pages on the
  same route base must share the capability key.
- The kernel's gate decides once on the page's key joined with the action's
  `#[Auth]` and `#[Csrf]`: a route without a capability of its own is still
  behind its page's. A refusal is the framework's 401 or 403.
- A safe request on a path of the page that matches no route renders the plugin's
  `AdminPageFallbackInterface`, bound in `services()`
  (`$builder->setAlias(AdminPageFallbackInterface::class, OrdersHome::class)`);
  without one, or for a POST, the entry answers 404 (405 when the page's route
  takes other methods). The entry matches once, with the kernel's own matcher,
  and the kernel runs the route the gate decided without matching again. A
  CORS preflight to the admin entry answers 404.
- A 200 HTML page for a plain GET sends its status, headers and cookies on
  `admin_init` and its body inside the admin shell. A redirect (a POST that
  redirects included), a download, JSON, an error or an Inertia response is
  emitted on `admin_init` and ends the request.

**The front entry** ([WP-008](docs/decisions/WP-008-rest-authorization-and-public-routes.md)
rules 20 to 22). `addRoute()` takes the router's shape: a name, a Symfony
path, the controller and its action, the captures' requirements and the
methods (never empty). Access is the action's `#[Auth]`: a route that
requires login must declare a capability of the map, and only
`#[Auth(login: false)]` opens one; a public POST still needs the nonce unless
the action also declares `#[Csrf(disabled: true)]`. WordPress's rewrite rule
is only the trigger: the route runs when WordPress matched that rule for this
plugin, never because a query variable names it, and Symfony takes the
captures from the path. `register()` flushes the rewrite rules once when they
changed. Front routes need pretty permalinks.

**Callbacks outside the kernel** (WP-008 rules 24 and 25). An `admin_post_*`
or `wp_ajax_*` handler, a menu callback, a shortcode or a filter that returns
domain data names a domain action that carries `#[Auth]` and asks
`WpCallbackGate` (`Kernel::get(WpCallbackGate::class)`):

```php
$this->on('admin_post_acme_approve', static function (): void {
    static::get(WpCallbackGate::class)->enforce(OrderActions::class, 'approve', WpSurface::Admin, ['POST']);
    // ... the handler's body runs only on a grant
});
$this->shortcode('acme_orders', static fn (): string => static::get(WpCallbackGate::class)
    ->isGranted(OrderActions::class, 'list', WpSurface::Front) ? render_orders() : '');
```

`enforce()` refuses a method outside the list (405) before the gate and ends
a refusal with `wp_die()` (401, 403), then `exit` if the site's `wp_die()`
handler returns; `isGranted()` answers false so the
callback returns its empty value. A GET action link is built with
`WpNonceVerifier::actionUrl()` and enforced with `nonceOnSafeMethod: true`.
`enforce()` with a safe method in its list for an action that checks CSRF
needs `nonceOnSafeMethod` spelled out (`false` for a page that only renders),
or it throws `LogicException`.

The library gates the user callbacks it registers for a plugin the same
way. `PrivacyRegistrar` (`Kernel::get(PrivacyRegistrar::class)`) runs a
provider's `export()` or `erase()` only when the gate grants that method,
which carries its own `#[Auth(capabilities: [...])]`: a refused exporter or
eraser returns a `WP_Error`, so the export fails visibly instead of looking
complete, and the erasure fails and reports nothing done. A provider that is
costly to build goes in with `addProviderFactory('acme-orders', static fn () => ...)`:
it is built once, inside the privacy filters, so a request that never opens
the privacy tools never builds it; a factory that fails answers an error for
its key only. `SettingsPageRegistrar`
(`Kernel::get(SettingsPageRegistrar::class)`) takes a capability key of the
map, with no default, for `register()` and `addPage()`: the `options.php`
save checks the mapped capability (`option_page_capability_<group>`), the
menu carries it, and the page callback calls `enforce()` with
`['GET', 'HEAD']` and `nonceOnSafeMethod: false` before it renders. The
option group and its options are the plugin's own: `register()` refuses
WordPress's groups (`general`, `reading`, `options` and the rest of
`options.php`), whose save must stay at `manage_options`, and a field named
after an option of WordPress (`default_role`, `users_can_register`,
`siteurl`, the role table and the rest) or after an option another group
registered:

```php
$this->on('admin_init', static fn () => static::get(SettingsPageRegistrar::class)
    ->register('acme', 'acme_general', acme_settings_tabs(), 'settings.manage'));
$this->on('admin_menu', static fn () => static::get(SettingsPageRegistrar::class)
    ->addPage('options-general.php', 'acme', 'Acme', 'Acme', 'settings.manage', SettingsActions::class, 'show', render_acme_settings(...)));
```

The library registers no block `render_callback`, no `register_rest_field()`
callback, no meta `auth_callback` and no heartbeat handler, and
`HostCallbackTableTest` refuses one in its own code. A plugin that
registers one gates it itself: a block render returns `''` on a refusal of
`isGranted()`. `WpCallbackGate` decides no REST request, so a
`register_rest_field()` callback has no gated helper yet; serve the field
from a route of the kernel instead.
`WpRouteAccessReport::rows()` lists the access of every admin, front and REST
route registered when it runs, a direct `WpRestKernel::registerRoute()` call
included. WP-CLI fires no `admin_menu`: before a console lists the routes,
call the function that loads the admin routes (`scanAnnotations()`) there too.

**One copy of the library per PHP process.** Every plugin on a site loads the
same `middag-io/wordpress` classes, and PHP keeps the copy of the first
autoloader that resolves them. The version that loads first wins for the whole
process, so every plugin on the site must accept the version that is loaded;
the `wp <root> doctor` report below shows the file each package's entry class
was loaded from and, when the package declares one, the autoloader it chose.

What the host must still do at boot:

- **Inject the component identity.** Build
  `new WpComponentContext($componentName, $assetVersion, $basePath)` once and
  bind it in your own container as the framework
  `HostComponentContextInterface`, so the services that need it (the REST,
  admin and public routing registrars, `CronRegistrar` (with a logger),
  `InertiaAdapter`,
  `EmailTemplateBuilder`) receive it by injection. Do **not** register it with the
  framework's `HostContext::set()`: that slot is one per PHP process, and with
  several plugins in one request the last plugin to boot would win.
- **Pass your own names.** An adapter default is the component name or the neutral
  `middaglib` marker, which names no plugin. Bind the classes with your plugin's own
  values:

  | Class | Default | Constructor argument |
  |---|---|---|
  | `WpConfigResolver` | the component name, `ACME_SHOP_` / `acme_shop_` | `$envPrefix`, `$optionPrefix` |
  | `WpHostEventBridge` | hook prefix `middaglib/` | `$hookPrefix` |
  | `WpHookfileLoader` | filter `middaglib_hookfiles`, file `middaglib_hooks.php` | `$filterName`, `$hookfileName` |
  | `WpTranslator` | text domain = the component name | `$textDomain` |
  | `WpObjectCacheAdapter` (`cache.app`) | the component name, `-` as `_` | `WpPluginOptions::$cacheGroup` |
  | `DiagnosticsRegistry` | filter `middaglib_diagnostics` | `$filterName` |
  | `DoctorCommandRegistrar` | WP-CLI root `middaglib` (`wp middaglib doctor`) | `$root` |

  A plugin reads only the settings under its own prefix, and a variable wins over
  an option. For another prefix, register the class in `services()`:

  ```php
  $builder->register(ConfigResolverInterface::class, WpConfigResolver::class)
      ->setArguments(['ACME_', 'acme_']);
  ```

  `$hookfileName` comes after `$logger`, so set it with a named argument:
  `new WpHookfileLoader(filterName: 'acme_hookfiles', hookfileName: 'acme_hooks.php')`.
- **Keep hookfiles out of the uploads folder.** A path that a plugin or a
  theme adds to the hookfile filter is PHP that runs on every request. Point
  it to the folder of the plugin or of the theme, never to the uploads folder
  or to another folder that the site writes to. The loader does not check it.
- **Know the input time zone.** A date-time a person types without an
  offset (`2026-12-11T10:00`), and a calendar date, are read in the time zone
  of the site (`wp_timezone()`, Settings > General; WP-006, row 48). A value
  with an offset keeps its own. To read them in UTC, bind the framework's
  provider in `services()`:

  ```php
  $builder->register(
      \Middag\Framework\Shared\Contract\InputTimeZoneProviderInterface::class,
      \Middag\Framework\Shared\Date\UtcInputTimeZoneProvider::class,
  );
  ```
- **Keep the protected store and the container dump out of the web.** Both
  live under the uploads directory by default
  (`middaglib-private/<plugin-slug>-<segment>`, with a random segment per
  site, and `middaglib-cache/<plugin-slug>`) with
  deny files for Apache (read only when AllowOverride allows AuthConfig)
  and IIS; on nginx add the two `location` rules, of the
  [store](API-STABILITY.md#protected-store) and of the
  [dump](API-STABILITY.md#container-dump), or point
  `WpPluginOptions::$privateDirectory` and `$containerDirectory` outside the
  web root. The protected store gives no confidentiality or integrity beyond
  the web server's denial: it encrypts nothing and adds no MAC, so encrypt a
  secret before you write it. It stores a name only when every extension
  of it is on an inert list, `txt`, `csv`, `json`, `pdf`, `png`, `jpg`, `jpeg`, `gif`, `zip`, `tar`, `gz` and `bin`,
  so a server that skips the deny rule has no script (`php`, `cgi`, `pl`,
  `py`, `jsp`...) to run and no page to serve; a name without an
  extension is refused too.
- **Reach an internal service on purpose.** The HTTP client refuses a private
  destination; allow the host through WordPress's
  `http_request_host_is_external` filter, and set a proxy with `WP_PROXY_*`.
  The link-local ranges and the known cloud metadata addresses stay refused
  for every host, allowed or not: `169.254.0.0/16`, `fe80::/10`,
  `fd00:ec2::254`, `fd00:ec2::23`, `100.100.100.200`, `192.0.0.192`,
  `fd00:c1::a9fe:a9fe`, `fd20:ce::254`, `fd00:42::42` and `168.63.129.16`,
  with their embedded IPv6 forms;
  a cloud whose metadata service has another address is not covered.
  The `proxy`, `no_proxy` and `bindto` options, and the `extra.curl` options
  that pick another address, proxy, socket, resolver or proxied URL
  (`CURLOPT_CONNECT_TO` and the others of WP-012 rule 20), are refused in a
  request and in `withOptions()`: a request connects only to its destination
  or to the site's proxy.

REST routes have one authorization model on both registrars: a
`RestControllerInterface` controller lists its routes (`routes()`, a list of
`RestRoute`) for `RestRouteRegistrar`, an attribute-routed controller declares
`#[Route]` for `RestRouteAttributeRegistrar`, and both register through
`WpRestKernel::registerRoute()`, the only caller of `register_rest_route()`.
A REST controller is a service tagged `middag.rest_controller` (a
`RestControllerInterface` is tagged automatically). Its permission callback is
the framework gate (`AccessGate::decide()`) on the request the factory
converted: login, then capability, then the `wp_rest` nonce, with 401
`unauthorized`, 403 `forbidden` and 403 `csrf_token_mismatch`. A stateless
write (an application password, or a bearer token the plugin's
`bearerTokenCheck` confirms, with no login cookie) needs no nonce: the
capability still applies. A browser header that names another origin is
still refused for an application password; a confirmed bearer token, whose
check names the current user, is accepted from any origin. A route without
`#[Auth]` requires login, `#[Auth(login: false)]` in the concrete controller
body makes it public, and the compile fails for a REST route that requires
login and declares no capability. CORS headers come only from the route's
`#[Cors]`, never from WordPress's echo of any origin, and a preflight is
answered before the gate decides. The action reads the converted request
(captures as named arguments, `#[MapRequestPayload]`), never `get_param()`.
Capabilities are domain keys of the plugin's `WpCapabilityMap`, checked with
`current_user_can()` for the user WordPress resolved. The object id of a meta
capability is the requirement's `instanceid` option, else the `instanceid` of
its capability definition's options, else the declaring `#[Auth]`'s
`instanceId`; 0 is a global check.

Admin page controllers that extend `AbstractWpController` resolve the object
id the same way: a capability inherited from an ancestor's `#[Auth]` is checked
with that declaration's `instanceId` (none means a global check), never with
the `instanceId` of a nearer declaration. Context levels are ignored. See
[WP-005](docs/decisions/WP-005-capability-object-id-resolution.md).

Shortcodes registered through `ShortcodeSupport::add()` or a
`ShortcodeDefinition` are sanitized by default: the handler's output goes
through `wp_kses_post()` before WordPress puts it on the page, so a handler
that echoes an author's attribute cannot inject `<script>`. A handler that must
return markup outside that allowlist carries the framework's
`#[TrustedOutput]` attribute (on the closure or function, on the invokable
class or its `__invoke()`, or on the method of a method callable) and then
answers for its own escaping.

See [WP-002](docs/decisions/WP-002-config-resolver-neutral-default-prefix.md),
[Configuration & Identity](https://docs.middag.dev/framework/reference/adapters/wordpress/configuration)
and [Routing Surfaces](https://docs.middag.dev/framework/reference/adapters/wordpress/routing-surfaces)
for the details.

Logging needs no priming: a class of the adapter that logs takes
`Psr\Log\LoggerInterface` by constructor, and the container injects the
plugin's logger.

### Queued messages and recurring commands

The bus is Symfony Messenger (WP-010). A plugin declares its transports in
`messengerOptions()` and that it has a failure table in `WpPluginOptions`;
the table is always `<table prefix>messenger_failures`:

```php
protected static function plugin(): WpPluginOptions
{
    return new WpPluginOptions(__FILE__, 'acme', 'acme_', schemaVersion: 1, failureTable: true);
}

protected static function messengerOptions(): MessengerOptions
{
    return new MessengerOptions(
        transports: [
            'async' => new TransportOptions('wp-action-scheduler://default'),
            'failed' => new TransportOptions('wp-failure://default?table=acme_messenger_failures'),
        ],
        failureTransport: 'failed',
    );
}
```

- Each queued message is one Action Scheduler action on
  `<component>_messenger_envelope`, in the group `<component>`. Without Action
  Scheduler the transport falls back to WP-Cron single events, each with a
  lease that redelivers it when its run dies. A message is JSON of at most
  7680 characters (Action Scheduler stores 8000, and a redelivery adds up to
  320); no PHP serialization is written or read.
- Handler retries are Symfony's retry strategy, and a delivery that is lost
  (the process died, or ran past its time) is one of the attempts that it
  counts, with its waits. A failed message goes to the
  failure table, which the schema step creates; `wp <root> failed
  show|retry|remove` (`MessengerCommandRegistrar`) runs Symfony's
  commands over it, and a retry claims the row so two operators never run it
  twice. The compile fails when a host transport has no durable failure
  transport (the table one, or one whose factory implements the framework's
  `DurableFailureTransportFactoryInterface`), or a table one on another table.
- The failure table keeps the content of each failed message, body and headers,
  until somebody retries or removes it; the library runs no retention over it.
  The plugin has three duties: a payload carries ids, never personal data or a
  secret; the plugin sets how long a row stays and deletes the older ones; and
  its eraser includes the table when a payload identifies a person.
- Send a message with the fact it is about: write both in the same transaction,
  put only ids in the message, and have the handler read the fact and end with
  no effect when it is not there. Do not send after the commit: a process that
  dies between the two loses the message, with no trace. The check in the
  handler is required, because on a site with a persistent object cache a
  message can survive the rollback of its transaction.
- A message runs as the user of its `UserContextStamp`; a WordPress user is an
  integer id above zero, and any other id sends the message to the failure
  transport unhandled.
- The runner of Action Scheduler may wait for a transaction that is open in another
  process, up to the limit of the database, and lose that turn. It happens with any
  plugin, with or without this library, and the next turn runs everything.
- `#[RecurringCommand]` with a fixed frequency of 60 seconds or more runs on
  WP-Cron. A cron expression (five fields or one of the six macros, in UTC) or
  a calendar frequency runs on Action Scheduler: install and activate the
  Action Scheduler plugin (or WooCommerce, which ships it) on the site, or
  require `woocommerce/action-scheduler` and include its `action-scheduler.php`
  from the plugin main file before `plugins_loaded`. Anything else fails the
  compile.
- One run at a time for each `#[RecurringCommand]`: a time that finds the run before it
  still going, or still in the queue, is skipped, with a `warning` in the log.
- `Kernel::deactivate()` parks the WP-Cron messages and clears the recurring
  schedule; `Kernel::activate()` restores them; `Kernel::uninstall()` removes
  the plugin's actions, events, options and failure table, and nothing of
  another plugin.
- Set `action_scheduler_failure_period` above the longest handler and keep
  handlers idempotent: delivery is at least once.

### A site that is not production

WordPress says what a site is, by `WP_ENVIRONMENT_TYPE` (a constant or a
variable), and answers `production` when nobody said it or the word is not one of
its four. Where it says `local`, `development` or `staging`:

- every e-mail that the plugin sends by the mailer of the container goes to one
  address, the setting `mail_safe_address` of the plugin
  (`ACME_MAIL_SAFE_ADDRESS`, or the option `acme_mail_safe_address`, with the
  prefixes of its `WpConfigResolver`, the component name by default), and to
  nobody else. Without a valid one, nothing is sent, and the log has a line;
- the administrator sees a notice that says so.

An e-mail that a plugin hands straight to `wp_mail()` does not pass here.

### What this library does not do on WordPress

- **It does not know that a site is a copy.** A copy of a production site that
  says nothing is production, and its e-mails reach customers. Set
  `WP_ENVIRONMENT_TYPE` in the copy before you start it.
- **It does not repeat a call to another system.** The client that a plugin
  receives makes each call once, and follows a write to another address only when
  the call names it. Work that has to be tried again goes to the queue, which
  repeats it.
- **It does not see a transaction that somebody ends by hand.** A `COMMIT`, a
  `ROLLBACK` or a statement that ends a transaction, sent straight through
  `$wpdb` inside a `transaction()`, ends it. The caller receives an error, and what
  came after that statement stays.
- **It keeps in the cache a value that is computed in a transaction that it did not
  open.** Code inside a `START TRANSACTION` sent straight through `$wpdb`, and outside
  any `transaction()` of a plugin, writes, computes a value and stores it in the cache.
  When that transaction is undone, the value stays there until it expires or is
  cleared. Do that work in `transaction()`, where the cache is neither read nor written.
- **It clears the cache after a transaction that it did not open, and not at the same
  instant.** What a plugin clears inside one is cleared at once, and once more after
  it ends: at the next question of the library to the server, or at the end of the
  request. Between the commit of the other code and that second clearing, a request may
  still read the old value. When the other code commits in a destructor, after the last
  function of the process, the old value may stay until it expires.
- **It does not hold an e-mail in a transaction that it did not open.** Inside a
  `START TRANSACTION` sent straight through `$wpdb`, an e-mail or a call to another
  system leaves at once unless it is inside a `transaction()` of a plugin, where it
  is refused. Use the queue, whose message is saved or undone with the rest.
- **It has no test on a real site that splits reads and writes.** The question whether
  a transaction is open goes through `$wpdb`. HyperDB and LudicrousDB send such a
  statement to a server that writes: that was read in their code, and not run.
- **It does not read a body before WordPress.** The REST API answers 400 to a
  broken JSON before the route, whoever sends it.
- **It does not make an address for a file.** The files are in a private folder,
  and a route of the plugin sends them. The store refuses a disk where it cannot
  replace a file safely, unless the plugin accepts that risk in the constructor of
  `WpPrivateFilesystem`: `acceptNotInOneStep` for a disk with no hard links, and
  `acceptNotWhole` for a folder that accepts no new file.
- **It does not hear that the process has to stop.** The work runs in the turns of
  Action Scheduler or of WP-Cron, inside a process of the site. What was running
  when that process ended waits for the time of a lost delivery, 5 minutes by
  default, and runs again.
- **It does not make strict what it does not write.** The writes of the library are
  strict, and the ones that your code sends straight through `$wpdb` keep the mode of
  WordPress, where a required column that is missing is saved empty. So do a write read by
  `fetch()` or `fetchAll()`, a `WITH ... UPDATE` on MySQL, a `LOAD DATA`, a
  `CREATE TABLE ... SELECT`, an `ALTER` that cuts what is saved, an `UPDATE IGNORE`, a
  write inside `PREPARE` and `EXECUTE` or `BEGIN NOT ATOMIC`, one after a comment of
  hints (`/*+ ... */`) that comes before the verb, and any write on a database that is not
  MySQL or MariaDB. The mode of a connection to MySQL is read once: code that changes it
  later is not seen.
- **It is not strict with HyperDB or LudicrousDB on MySQL.** They send each statement to the
  server of its table, and the hint that makes a write strict hides the table from them. So
  every write keeps the mode of the connection there. To have the strict mode, turn it on in
  the server, with `STRICT_ALL_TABLES` in its `sql_mode`. HyperDB keeps that mode. LudicrousDB
  takes it off, as WordPress does, unless the filter `incompatible_sql_modes`, in its
  `db-config.php`, leaves it. It then holds for WordPress and for every plugin of the site.
  On MariaDB the writes of the library are strict with both.
- **The end `held` is only for work that was lost.** A message that waits for a person
  because its process died is in the failure table as held. When the handler itself decides
  that a person has to look, it throws the exception of Symfony that is not tried
  again, and the message is in the same table, as a failure.
- **A message that a person repeats runs at once.** `messenger:failed:retry` runs it in the
  process of the command, and does not put it back in the queue. Nobody else takes it
  meanwhile.
- **It names a type that declares nothing in each process that loses one.** The warning
  about a type with no `onLost` comes once for each process, and here each turn is another
  process, so the same type can be named more than once.
- **It does not always know that the object cache is off.** WordPress gives one
  answer to "it is not there" and to "the server is off". The pool writes a small
  entry to know, once in each request that reads an entry that is not there. So the first
  reading waits twice, and then nobody waits for the pause of the cache. A drop-in that keeps the entries in the memory of the request
  while its server is off hides it.

### Boot diagnostics

`Middag\WordPress\Diagnostics` answers "did my package boot?" from the command
line. Each package declares a `PackageProbe` (name, version, kernel class,
optional entry class and extra checks) on a `DiagnosticsRegistry` from its main
plugin file, before the kernel boots. The registry rides on a WordPress filter,
so every plugin that shares the filter name meets in one report.
`DoctorCommandRegistrar` adds `wp <root> doctor`, which prints a `BootReport`
(autoloader resolved and from which file, kernel booted, version, the package's
own checks). It exits `1` when a check fails or an expected package never
registered (`--expect=a,b`), `2` when the call is wrong, such as an unknown
option, and `0` otherwise; `--strict` also fails on warnings and `--format=json`
prints one JSON document. A check that throws is a failure with the type of the
error and the id of the request; the text of the error is in the log, under that id.

```php
$registry = new DiagnosticsRegistry('acme_diagnostics');
$registry->register(new PackageProbe('acme-shop', ACME_SHOP_VERSION, AcmeShopKernel::class));
(new DoctorCommandRegistrar(new DoctorCommand($registry, ['acme-shop']), 'acme'))->register();
```

A gate should pass the full package list with `--expect` (for example
`wp acme doctor --expect=acme-shop,acme-quotes`). The constructor list only
runs when the package that registered the command loaded, so it cannot catch
that package's own absence. A package whose bootstrap chooses between
autoloaders passes the chosen file as `PackageProbe::$autoloaderPath`, and the
`autoload` check reports it.

The built-in checks prove boot, not render. A package can add a
`DiagnosticCheckInterface` (or a `CallbackCheck`) with `CheckScope::Render`,
for example "the admin page still emits its HTML shell and the core script
bundles". Until one runs, the report states that it covers boot only.

## Development

```bash
git clone https://github.com/middag-io/middag-php-wordpress
cd middag-php-wordpress
composer install
```

Run the quality gates and the test suite:

```bash
composer check   # PHP-CS-Fixer + Rector (dry-run) + PHPStan
composer test    # PHPUnit (includes the boundary and architecture guards)
```

The integration suite (`tests/Integration`) runs on a real WordPress and a real
MySQL or MariaDB database; see [`tests/Integration/README.md`](tests/Integration/README.md).

`composer.json` pins `config.platform.php` to `8.3.0`, so Composer resolves the
lowest PHP of the range locally. `composer.lock` is gitignored, like a typical
library. Git hooks are configured automatically via `post-install-cmd`; the
`commit-msg` hook enforces [Conventional Commits](https://www.conventionalcommits.org/).
See [`CONTRIBUTING.md`](CONTRIBUTING.md) for the contributor setup.

### Releases

Releases are managed by [release-please](https://github.com/googleapis/release-please).
The library shares only the MAJOR with the other open-source `middag-php-*`
libraries; MINOR and PATCH are per library, and the supported WordPress
versions belong to this adapter. See [`API-STABILITY.md`](API-STABILITY.md) and
[Versioning and compatibility](https://docs.middag.dev/libraries/reference/versioning-and-compatibility/).

## Help and status

- **Status:** support starts at `2.0.0`. See
  [Versioning and compatibility](https://docs.middag.dev/libraries/reference/versioning-and-compatibility/).
- **Documentation:** [Reference — WordPress Adapter](https://docs.middag.dev/framework/reference/adapters/wordpress/)
  on docs.middag.dev.
- **Questions and bugs:** [GitHub issues](https://github.com/middag-io/middag-php-wordpress/issues).
- **Security reports:** see [`SECURITY.md`](SECURITY.md). Do not open a public
  issue.
- **Changes:** [`CHANGELOG.md`](CHANGELOG.md).

## Maintenance

The `middag-php-*` libraries are maintained by MIDDAG for its own plugins.
Issues and pull requests from outside are handled on a best-effort basis, with
no response-time commitment. Security reports follow
[`SECURITY.md`](SECURITY.md). Conduct reports and open-source questions go to opensource@middag.io;
services and commercial enquiries go to services@middag.io.

## License

Licensed under the [Apache License 2.0](LICENSE). See [`NOTICE`](NOTICE) for
attribution.
