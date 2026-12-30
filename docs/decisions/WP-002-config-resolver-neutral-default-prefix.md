---
title: 'Config resolver neutral default prefix, injected per-plugin identity, and static state only in the closed list of the base kernel'
status: accepted
date: 2026-07-31
last-updated: 2026-12-30
lang: en
domains: [wordpress, config, kernel]
deciders: [leadership]
decision: 'Each plugin injects its own identity and prefixes; adapter defaults stay neutral or derive from the component name, and the config resolver has no default of its own; the adapter''s only static state is the closed list of WP-011, keyed by plugin kernel class.'
related: [WP-001, WP-003, WP-011, middag-php-framework:FW-015, middag-php-framework:FW-016, middag-php-moodle:MDL-026]
enforced_by:
  mdgstan: []
  docs: []
---

# WP-002: Config resolver neutral default prefix, injected per-plugin identity, and static state only in the closed list of the base kernel

## Context

Several WordPress plugins built on this adapter can run in one PHP process and one request, and some of them are not MIDDAG plugins. Anything process-wide in the adapter (a static property, the framework's single host-identity slot, a default prefix) is then shared by all of them and the last writer wins. A default that carries a plugin name also hands that name to every consumer that configures nothing. The rule has to make plugins in one request never share a kernel, identity, prefix, schedule or nonce action.

Options considered:

1. One static kernel singleton for the process and the framework's process-wide host-identity slot.
2. Plugin-named defaults (`MIDDAG_` / `middag_`), documented as "override in production".
3. No defaults at all: every identity and prefix argument is required.
4. Identity, prefixes and the kernel instance belong to each plugin: the plugin declares its own kernel class over the adapter base, which keeps one instance per plugin class; identity is an instance injected through the plugin's container; the adapter's defaults are neutral library markers or derive from the component name. ← chosen

## Decision

The adapter's static state is the closed list of WP-011: the base kernel `WpKernel` keeps its instances, the serving-plugin record and the shutdown-guard flag, the first keyed by the plugin kernel class (`static::class`), each with a reset seam. No other class of the adapter declares a static property. Each plugin declares `final class Kernel extends WpKernel`, so each plugin has its own kernel under its own namespace (WP-011, FW-016). Component identity (name, asset version, base path) is a value the plugin builds and injects through its own container into every service that needs it; WordPress plugins never use the framework's process-wide host-identity slot. The hookfile file and filter names carry `middaglib`, a marker meaning "this library, not configured". The config resolver takes its two prefixes as required arguments, and the ones of the kernel derive from the injected component name, as the text domain, the object cache group and the host event hook prefix do (WP-011, WP-012). Each plugin, MIDDAG's included, passes its real prefixes in `WpPluginOptions`.

The Moodle adapter follows the same model: every plugin boots its own kernel there too (MDL-026, FW-016).

## Symfony reference

This record uses no Symfony component of its own. The container that carries the injected identity is the framework's (FW-012, FW-022), and WP-011 holds the references.

## Deliberate exceptions

- **The base kernel keeps static state.** `HostKernelInterface` has static entries, so `WpKernel` keeps a closed list of static points, keyed by plugin class where they hold plugin state: today the instance map, with the serving-plugin record and the shutdown-guard flag to join it (WP-011).
- **The hookfile names default to a library marker.** No plugin name reaches a third-party consumer.
- **The Inertia configuration is process-wide.** Only the serving plugin's `InertiaRequestListener` writes it, on the main request (WP-011).

## Tests that prove it

| Clause | Test | State |
|---|---|---|
| The adapter's static points are the closed list of WP-011 | tests/Architecture/WpStaticSurfaceListTest::theStaticPointsAreTheClosedList | coded |
| The base kernel keeps one instance per plugin kernel class, and boot is per plugin | tests/Runtime/KernelSlotPerPluginTest::twoPluginKernelsKeepTheirOwnInstance, ::aStaticEntryNeverReadsAnotherPluginsKernel | coded |
| Config prefixes are injected | test `tests/Config/WpConfigResolverTest.php` | coded |
| The settings of a plugin have the names of its component, and no other name is read | tests/Config/WpConfigResolverTest::aComponentReadsOnlyItsOwnNames; tests/Runtime/SettingsNamesTest::aPluginThatSaysNothingReadsOnlyTheNamesOfItsComponent | coded |
| Routing namespaces derive from the injected component name | test `tests/Architecture/RoutingBrandLiteralTest.php` | coded |
| No plugin-named default anywhere in `src/`, comments and docblocks included | test `tests/Architecture/NoPluginNamedDefaultTest.php` | coded |
| Kernel, identity injection, config resolution and defaults | doc `docs-middag-dev:docs/framework/reference/adapters/wordpress/configuration.md` | coded |

## Consumer impact

- **WordPress plugins built on middag-io/wordpress:** declare their own kernel class over `WpKernel`, pass their real prefixes, text domain and cache group in `WpPluginOptions`, and never read the framework's host-identity slot.
- **The WordPress boilerplate:** ships a plugin kernel with its own prefixes and the configuration documentation of this record.

## Amendments

- **2026-12-28.** The config resolver keeps its neutral default, and a plugin that leaves it gets one `warning` per build of its container. Before, nothing told the plugin that it shared its settings with every other plugin that named none.
- **2026-12-30.** The config resolver has no default prefix and reads no shared name. Before the stable 2.0.0 a break is direct, with no old name beside the new one, by leadership. Two sentences of 2026-12-28 and 2026-12-29 left with it: the `warning` for a plugin with no name, and the reading of the shared names behind the ones of the component.
