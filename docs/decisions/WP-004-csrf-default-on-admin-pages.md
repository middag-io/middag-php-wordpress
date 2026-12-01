---
title: 'CSRF default-on for admin pages'
status: accepted
date: 2026-12-01
last-updated: 2026-12-01
lang: en
domains: [wordpress, security, http]
deciders: [leadership]
decision: 'Admin page mutations need the component nonce by default; #[Nonce] names another action or opts out explicitly.'
related: [WP-001, middag-php-moodle:MDL-022]
supersedes: []
superseded_by: null
enforced_by:
  mdgstan: []
  docs: []
---

# WP-004: CSRF default-on for admin pages

## Context

Admin pages registered with `AdminRouteRegistrar` run through the framework HTTP kernel. Up to `2.0.0-rc.1` the only nonce check on that path was the `#[Nonce]` attribute, read by `WpHttpKernel`: a POST, PUT, PATCH or DELETE to a page action without `#[Nonce]` reached the controller with no CSRF check. `CsrfGuard`, which verifies the component nonce that the Inertia adapter shares as `csrf_token`, had no caller in the package. The Moodle adapter checks the sesskey by default (MDL-022), so the two adapters gave a different default for the same controller code. The check also depended on the injected kernel: a consumer that passed the plain framework kernel lost `#[Nonce]` as well.

## Decision

- `AdminRouteRegistrar::dispatch()` checks CSRF on every POST, PUT, PATCH and DELETE before the kernel runs. Safe verbs pass.
- By default the request must carry the component nonce (`CsrfGuard::nonceAction($component)`, the `csrf_token` shared prop) in the `X-WP-Nonce` header or the `_wpnonce` field.
- `#[Nonce('action')]` on the action or its class (method wins over class) replaces the default with that action, read from the attribute's `param` field, then the `X-WP-Nonce` header. The registrar verifies it whatever kernel is injected; `WpHttpKernel` keeps verifying it as before.
- `#[Nonce(require: false)]` is the explicit opt-out. A required `#[Nonce]` without an action is refused when the attribute is built, so an empty action never means "no check".
- A failed check answers 403 with the `CsrfGuard` JSON envelope (`csrf_check_failed`) and never reaches the controller. 403, not 419, because the Inertia client treats 419 as an expired session.
- The check runs on the method the kernel will see: the registrar builds the request first and matches and checks with its method, so an `X-HTTP-Method-Override` header (or `_method`, when the application enables it) cannot route the request to an action other than the one checked. Method names are compared in upper case; `HEAD` is safe.
- A state change on `GET` is the consumer's responsibility: safe verbs are never checked. The fallback that runs when no route matches gets no CSRF check, so it must only render.
- A class-level `#[Nonce]` is not inherited: the attribute is read on the action and on the controller's own class, and a subclass falls back to the component nonce. With CSRF on by default the class-level attribute only opts out or names another action, so not inheriting it fails closed. (`#[Auth]` and `#[Middleware]` of the REST kernel are the opposite case: they protect, so the kernel resolves them on the action method, then the same method on the ancestors, then the controller class, its traits and its ancestors, the nearest declaration winning; an `#[Auth]` on an implemented interface is refused.)
- Public routes (`PublicRouteRegistrar`) keep `#[Nonce]` as their only nonce check, and REST routes keep the WordPress REST cookie nonce (`X-WP-Nonce`), unchanged.

## Consequences

- (+) The same controller code gets a CSRF check on WordPress and on Moodle by default.
- (+) The check no longer depends on the kernel the consumer injects.
- (−) An admin action that cannot carry a nonce (a third-party callback posted to an admin URL) must opt out with `#[Nonce(require: false)]` and authenticate another way.
- (−) A client that posted to admin pages without the shared `csrf_token` now gets a 403.

## Enforcement

| Decision clause | Verification | State |
|---|---|---|
| Mutating admin requests without the component nonce get a 403 and never reach the kernel | test `tests/Admin/AdminRouteRegistrarTest.php` | coded |
| `#[Nonce('action')]` replaces the default; `#[Nonce(require: false)]` opts out; method wins over class | test `tests/Admin/AdminRouteRegistrarTest.php` | coded |
| A required `#[Nonce]` needs an action | test `tests/Admin/AdminRouteRegistrarTest.php` | coded |
| Matching and the check use the method the kernel sees (method override, case, `HEAD`) | test `tests/Admin/AdminRouteRegistrarTest.php` | coded |
