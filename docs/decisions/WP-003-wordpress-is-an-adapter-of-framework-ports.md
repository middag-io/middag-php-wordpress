---
title: 'WordPress is an adapter of the framework ports'
status: accepted
date: 2026-12-04
last-updated: 2026-12-04
lang: en
domains: [wordpress, adapters, portability]
deciders: [leadership]
decision: 'This OSS package implements the framework ports with native WordPress APIs, native first; each consuming plugin declares its own kernel class over the adapter base, and every governed concern stays out of the package.'
related: [WP-001, WP-002, WP-006, WP-008, WP-011, WP-013, middag-php-framework:FW-011, middag-php-framework:FW-015, middag-php-framework:FW-016, middag-php-framework:FW-020, middag-php-framework:FW-022, middag-php-moodle:MDL-001, middag-php-moodle:MDL-026]
enforced_by:
  mdgstan: []
  docs: []
---

# WP-003: WordPress is an adapter of the framework ports

## Context

The framework reaches a host only through ports, each with an OSS default or a place on the closed list of ports that the composition or the host binds (FW-015). WordPress already has its own mechanism for much of what those ports describe: action and filter hooks, WP-Cron and Action Scheduler, `$wpdb`, options, `wp_mail`, the uploads directory, user meta and session tokens, nonces and capabilities. This package has to decide how it implements the ports on WordPress, and what it leaves out so that any WordPress plugin, not only a MIDDAG product, can use it.

Several plugins built on the package share one PHP request, and each of them is a different product with its own container. That shapes the decision as much as the ports do (FW-016).

The options that fail:

- A WordPress subtree inside the framework, guarded by a whitelist of host calls. The framework would name a host namespace and call host functions, which its portability gate forbids (FW-015).
- An adapter that runs the framework's own in-memory mechanisms inside WordPress, for example host events through the framework hook manager, and ignores the native APIs. A satellite plugin or a theme then cannot hear a host event with `add_action()`.
- An adapter that also ships product infrastructure: token authentication, governed domain concerns and a ready-made composition root. Such an adapter decides for every consumer what is bound, and it cannot be used without the product.
- An adapter that keeps one kernel for the process. Today the library's `Kernel` has a static API whose singleton storage is a static property on the consumer's own subclass (`src/Runtime/Kernel.php:68`, `:88`-`:127`, `:235`), and a `WpBootstrap` that registers every binding public (`src/Runtime/WpBootstrap.php:47`, `:55`-`:74`). Two products in one request have no rule for where their containers, facade containers, hook prefixes or nonce actions live.

Two more parts of the code today run beside the framework instead of on its ports: a `RequestAuthenticatorInterface` that duplicates the framework's `AuthenticatorInterface` (`src/Http/Contract/RequestAuthenticatorInterface.php:33`), and a `HookRegistrar` that discovers classes by walking directories beside the framework's `ServiceDiscovery` (`src/Hook/HookRegistrar.php:88`-`:166`).

## Decision

`middag-io/wordpress` is a separate OSS adapter package and the only place where WordPress APIs meet framework code. It implements the framework ports with WordPress's own mechanisms whenever WordPress has one, ships no governed concern, and keeps no process-wide state beyond the closed list of the base kernel (WP-011).

- **Native first.** A host event becomes a WordPress action that any plugin or theme can hear with `add_action()`: `WpHostEventBridge` (`@api`) sends it with a hook prefix derived from the component name (WP-011). Asynchronous work goes through the Messenger transport over Action Scheduler (WP-010). The database port wraps `$wpdb`. The session is a host session storage over user meta and transients (WP-013). Capabilities are `current_user_can()` and CSRF is the WordPress nonce (WP-008). Optional host features such as WooCommerce are probed at runtime and never required.
- **One authentication contract.** Login is the framework's `AuthenticatorInterface`, bound by the library to the WordPress user (`WpAuthenticator`, WP-006, WP-008). The library has no `RequestAuthenticatorInterface` beside it, and no alias. The authenticator is not replaceable: a bearer token reaches it through a token plugin on `determine_current_user`, which the product declares (WP-008 rule 7). Every governed concern lives in proprietary packages downstream, which build on the same ports.
- **One discovery.** Services, hook classes and listeners are discovered by the framework's `ServiceDiscovery` and its tags. The library has no hook registrar and no directory walk of its own (WP-011).
- **One kernel per product, declared by the product.** Each plugin declares `final class Kernel extends WpKernel` and its values in `WpProductOptions`; the adapter base owns the boot, the build order, the dump and the failure boundary, and keeps one instance per product class (WP-011, FW-016). `WpBootstrap` is an instance of the framework's `BootstrapInterface`. Each plugin has its own container, `WpComponentContext`, facade slot and Model slot. The adapter's own static state is a closed list keyed by product class, and no class of the library reads the `HostContext` slot (FW-015, FW-016).
- **Private by default.** Every binding is private. A service is public only as a facade accessor or when its definition carries the tag `middag.host_entry` (FW-022, WP-011).
- **Every entry goes through the one gate.** A route, a menu page, a shortcode or any callback that returns domain data or changes state from request input calls `AccessGate::decide()`. A callback that reads no request input is a system callback and is not gated (FW-020, WP-008).
- **A product can replace a default, within limits.** A product that has a better answer for a port redefines the binding in its kernel's `services()`. The authenticator is not replaceable (WP-008), the logger's redaction and fail-safe decorators stay (WP-009), and the library never imports proprietary code.

## Symfony reference

The package implements framework ports, and where a Symfony contract is the port, it implements that contract. The references that carry this record are in the records that fix each part: the container, the dump and the event dispatcher in WP-011, the session storage and `Session` in WP-013, and the HTTP entry in WP-007. This record adds one rule of the framework that the whole package follows: a host implements the part of a Symfony contract that only a host can write (a mail transport, a translator, a cache adapter, a session storage, a client decorator), and the framework builds the rest (FW-015).

| Concern | Reference | Record |
|---|---|---|
| A host writes the session storage; the framework builds `Session` and the bags | `symfony/http-foundation Session/Storage/SessionStorageInterface.php:22` (7.4 and 8.1) | WP-013 |
| A host does not run Symfony's application kernel: the container is compiled and dumped by the adapter's base kernel for each product | `symfony/http-kernel Kernel.php:420`, `:709` (7.4); `symfony/dependency-injection Kernel/KernelTrait.php:120`, `:359` (8.1) | WP-011 |
| Typed events run on the Symfony dispatcher | `symfony/event-dispatcher-contracts EventDispatcherInterface.php:32` (7.4 and 8.1) | WP-011 |

| WordPress host fact (6.9.4) | File | Line |
|---|---|---|
| Every active plugin file is included before `plugins_loaded` fires, so plugins share one process | `wp-settings.php` | `:593` |

## Deliberate exceptions

- **Host events do not pass through the framework hook manager.** The WordPress adapter delivers them as native actions, and the Moodle adapter delivers them through the in-memory `HookManager`, so the two hosts differ. A satellite plugin hears a WordPress event with `add_action()` and needs no MIDDAG code (FW-007).
- **Without Action Scheduler, queued messages run on WP-Cron.** WP-Cron is traffic-driven and has no retry and no claiming, so WP-010 gives the fallback a unique argument per message and a lease that redelivers a run that dies; a cron expression or a calendar frequency needs Action Scheduler.
- **A token-authenticated API needs a token plugin.** The package carries no token codec and no token logic; the product declares that it accepts bearer tokens (WP-008).
- **The package depends on a product kernel.** It does nothing until a plugin declares its kernel class and calls `init()`. A site that installs it alone gets no behaviour.
- **Plugins that share one copy of `Middag\*` share its classes.** Every product declares its own slots, and the Inertia configuration is written only by the serving product (FW-016, WP-011). Every product on a site runs the same middag-io library versions and the same Symfony minor, which each product checks at boot and reports as an administrator notice on a mismatch (WP-011).

## Tests that prove it

| Clause | Test (under `tests/` of middag-io/wordpress) | State |
|---|---|---|
| `src/` names only the OSS MIDDAG namespaces (`Middag\WordPress`, `Middag\Framework`, `Middag\Ui`) and no other package | `tests/AdapterPluginIsolationTest::fileNamesOnlyOssMiddagNamespaces` | coded |
| No product name in a string literal of `src/`, table names included | `tests/Architecture/NoProductNamedDefaultTest::sourceFileNamesNoProduct` | coded |
| No bundled token authentication | `tests/Architecture/NoBundledTokenAuthTest::sourceFileDoesNotBundleJwtTokenAuth` | coded |
| No unused runtime dependency in `composer.json` | `tests/Architecture/NoUnusedRuntimeDependencyTest::requiredPackageIsUsedBySource` | coded |
| The adapter's static points are a closed list | `tests/Architecture/WpStaticSurfaceListTest::theStaticPointsAreTheClosedList` (WP-011) | planned |
| Each product declares its own kernel class over the adapter base | `tests/Runtime/KernelSlotPerProductTest::twoProductKernelsKeepTheirOwnInstance` (WP-011) | planned |
| No `RequestAuthenticatorInterface` beside the framework's `AuthenticatorInterface` | `tests/Architecture/NoParallelAuthenticationTest::noRequestAuthenticatorNoWpHttpKernelNoNonceAttributeNoCsrfGuard` (WP-004) | planned |
| No hook registrar and no `HookInterface`; hook classes come from the framework's discovery | `tests/Architecture/NoParallelHookContractTest::hookRegistrarAndHookInterfaceDoNotExist` (WP-011) | planned |
| No class of `src/` reads the `HostContext` slot | `tests/Architecture/NoHostContextSlotTest::noLibraryClassReadsTheHostContextSlot` | planned |
| `WpBootstrap` implements `BootstrapInterface`, has no static member, and every binding it makes is private | `tests/Runtime/WpBootstrapTest::implementsBootstrapInterfaceWithNoStaticMember`, `tests/Runtime/HostVisibilityTest::everythingIsPrivateByDefault` (WP-011) | planned |
| The baseline bootstrap binds the framework ports to WordPress implementations and a fresh builder compiles with the framework passes | `tests/Runtime/WpBootstrapTest::bindsEveryPort`, `tests/Runtime/WpBootstrapConformanceTest` (WP-011) | planned |
| Host events are native WordPress actions | `tests/Bus/WpHostEventBridgeTest::dispatchBroadcastsANativePrefixedAction` | coded |
| Two plugins in one request have two hook namespaces for host events | `tests/Bus/WpHostEventBridgeTest::listenersOfTwoComponentsDoNotCross` | planned |
| Two plugins in one request resolve their own container, slots, nonces and text domain | `tests/Runtime/TwoPluginsOneRequestTest::eachPluginResolvesItsOwnContainer` (WP-011) | planned |

## Consumer impact

- **WordPress products built on middag-io/wordpress:**
  - declare their own kernel class over `WpKernel` with `WpProductOptions` (WP-011);
  - accept bearer tokens only through a token plugin and the `bearerTokenCheck` option, with no authenticator of their own;
  - hear and publish host events as native WordPress actions under their own prefix;
  - register hook classes through `HookRegisterInterface` and the framework's discovery, and keep governed concerns in their own packages;
  - align every middag-io library version and the Symfony minor with the other plugins on the site; the `Middag\*` namespaces are never scoped.
- **The WordPress boilerplate:** ships the one product kernel of WP-011 and binds nothing else that the package does not bind by default; it has no authenticator interface and no hook registrar of its own.
- **The demo's WordPress shell:** is a plugin with its own product kernel and slots, shows a host event heard by `add_action()` from a second plugin, and runs beside that second plugin in one request without crossing containers.
