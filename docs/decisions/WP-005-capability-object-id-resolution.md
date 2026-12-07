---
title: 'Capability object id resolution'
status: accepted
date: 2026-12-02
last-updated: 2026-12-02
lang: en
domains: [wordpress, security, http]
deciders: [leadership]
decision: 'A capability requirement is checked with the object id of the highest source that has the `instanceid` key; context levels are ignored; a declaration without an instance id is a global check, never another declaration''s id.'
related: [WP-001, WP-004, middag-php-framework:FW-018]
enforced_by:
  mdgstan: []
  docs: []
---

# WP-005: Capability object id resolution

## Context

The framework joins every `#[Auth]` on an action's path and hands the adapter two surfaces: a flat string list of capabilities with the single, nearest declared `context` and `instanceId`, and the rich requirements, each carrying the scope of the declaration that brought it (FW-018). Up to `2.0.0-rc.1` the page-controller base read only the string surface, so a capability inherited from an ancestor's `#[Auth]` was checked with the `instanceId` of a nearer declaration: a check on the wrong object, which can grant access the ancestor did not. It also ignored requirements given as a capability definition class, which were then never checked.

FW-018 resolves the checked scope with `CapabilityRequirement::scope()`, which takes level and instance id as one pair and refuses an instance id that comes without a `contextlevel`. WordPress has no context levels: a meta capability takes only an object id (`current_user_can('edit_post', 123)`), and `#[Auth(capabilities: ['edit_post'], instanceId: 123)]` without a `context` is the normal form on this host. Applying `scope()` would deny it.

## Decision

- WordPress resolves only the object id of a requirement. It comes from the highest source that has the `instanceid` key:
  1. the requirement's `options`;
  2. its capability definition's `capabilityOptions()` (a definition object, or the definition built from a definition class through the container, else a constructor without arguments);
  3. the scope of the `#[Auth]` that declared it: its declaration scope, on every surface: the framework's `AccessRequirementReader` joins the `#[Auth]` of the class and of the action for admin page controllers, front routes and REST routes alike (`WpRestKernel::authorize()` reads it through the same reader).
- `contextlevel`, in any source, is ignored, and `CapabilityRequirement::scope()` is not used, because it refuses an instance id without a `contextlevel`.
- A declaration that sets no instance id is a global check. It never takes another declaration's id. A requirement that did not come through the join (one built directly, with no declaration scope) and has no `instanceid` option is a global check too.
- An object id of 0 is a global check (`current_user_can($capability)`). Core meta capabilities such as `edit_post` then map to `do_not_allow` and are denied.
- An `instanceid` that is not a non-negative integer (an integer string counts) is denied without a check, and never falls back to a lower source: null, a negative, a float or a non-numeric string.
- A requirement whose capability cannot be resolved (a definition class that cannot be built) is denied, never skipped.
- The framework's `RouteAccessListener` applies `#[Auth]` before the action runs, with one decision for the joined requirement: every requirement with its own object id, then every string capability no requirement covers, with the string surface's instance id. `WpCapabilityChecker` called directly, outside the kernel, checks at once.

## Consequences

- (+) An inherited capability is checked on the object its own declaration names, on admin pages and on REST alike.
- (+) Definition classes and the definition's options are honoured on both surfaces.
- (−) The rule differs from `scope()` in the framework: an instance id without a level is accepted here. The difference is limited to the level, which has no meaning on WordPress.
- (−) An explicit `instanceid` option of null is now denied on REST, where it used to fall back to the declaration's `instanceId`.

## Enforcement

| Decision clause | Verification | State |
|---|---|---|
| Ancestor declarations keep their own instance id; none means global | tests/Http/WpHttpKernelRequirementScopeTest::anAncestorDeclarationKeepsItsOwnInstanceId, ::aDeclarationWithoutAnInstanceIdIsAGlobalCheck | coded |
| Source order: requirement option, definition option, declaration | tests/Http/WpHttpKernelRequirementScopeTest::objectIdSourceOrderIsRequirementOptionThenDefinitionOptionThenDeclaration, tests/Http/WpRestKernelDefinitionScopeTest::objectIdSourceOrderIsRequirementOptionThenDefinitionOptionThenDeclaration | coded |
| A requirement set outside the join is a global check; 0 is global; invalid ids deny | tests/Http/WpHttpKernelRequirementScopeTest::aRequirementSetOutsideTheJoinIsAGlobalCheck, ::anObjectIdOfZeroIsAGlobalCheck, ::anInvalidInstanceIdIsDeniedWithoutACheck | coded |
| An unbuildable definition class is denied | tests/Http/WpHttpKernelRequirementScopeTest::anUnbuildableDefinitionClassIsDenied | coded |
