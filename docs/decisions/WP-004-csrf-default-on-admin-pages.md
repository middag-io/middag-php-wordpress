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

- `AdminRouteRegistrar::dispatch()` checks CSRF on every request before the kernel runs, except GET, HEAD and OPTIONS, which are the only safe methods (an allow-list: an unknown verb needs the nonce).
- By default the request must carry the component nonce (`CsrfGuard::nonceAction($component)`, the `csrf_token` shared prop) in the `X-WP-Nonce` header or the `_wpnonce` field.
- `#[Nonce('action')]` on the action or its class (method wins over class) replaces the default with that action, read from the attribute's `param` field, then the `X-WP-Nonce` header. The registrar verifies it whatever kernel is injected; `WpHttpKernel` keeps verifying it as before.
- `#[Nonce(require: false)]` is the explicit opt-out. A required `#[Nonce]` without an action is refused when the attribute is built, so an empty action never means "no check".
- A POST overridden to GET, HEAD or OPTIONS still needs the nonce: the check also judges the raw request method, while routing uses the effective one. A failed check answers 403 with the `CsrfGuard` JSON envelope (`csrf_check_failed`) and never reaches the controller. 403, not 419, because the Inertia client treats 419 as an expired session.
- The check runs on the method the kernel will see: the registrar builds the request first and matches and checks with its method, so an `X-HTTP-Method-Override` header (or `_method`, when the application enables it) cannot route the request to an action other than the one checked. Method names are compared in upper case. An invalid method override (one Symfony rejects as suspicious) is answered with 403 and reaches neither the kernel nor the fallback.
- A state change on `GET` is the consumer's responsibility: GET, HEAD and OPTIONS are never checked. The fallback that runs when no route matches gets no CSRF check, so it must only render.
- `#[Nonce]` is read along the controller's path, with the rule the REST kernel applies to `#[Auth]`. An opt-out (`#[Nonce(require: false)]`) counts only in the body of the concrete class: on a method the class writes itself (a method rewritten there over a trait method included), which then decides alone, or on the class itself when no protective method-level declaration exists on the path. An opt-out on an inherited parent method, on a trait method, on a trait method aliased to the action, on a parent class or on a trait is ignored. Otherwise the nearest protective `#[Nonce('action')]` applies: on the declarations of the action method first (the executed method, then the same method on its traits, aliases and ancestors), then on the classes (the concrete class and its traits, then each ancestor and its traits). Only one nonce is checked per request, so the nearest declaration wins. With no protective declaration the component nonce applies. `AdminRouteRegistrar` and `WpHttpKernel` share this resolution, so it holds when the kernel runs without the registrar.
- REST `#[Auth]` collects every declaration on the path: the executed method and the same method on every ancestor and trait (aliases included, names compared case-insensitively), the concrete class, every ancestor, and the traits of all of them (nested included). Every protective declaration must pass, each with its own `instanceId`, so a nearer declaration never weakens a stricter one. An opt-out (`login: false`) is honoured only in the body of the concrete class: on a method the class declares itself (not one it inherits or imports from a trait), which then decides alone, or on the class itself, and then only when no protective method-level declaration exists on the path. Anywhere else it is ignored, and with no protective declaration left login is required.
- REST `#[Middleware]` accumulates over the same path and never replaces: for each class from the root ancestor down, its traits' middleware then its own, then each declaration of the action method from the root-most down to the executed one; the same middleware runs once.
- `#[Auth]` or `#[Middleware]` on an implemented interface (on the interface or its method) is refused: authorization answers 403, and dispatch fails loudly without running the action.
- `#[Nonce]` on an implemented interface (on the interface or its method) is refused the same way: `AdminRouteRegistrar` and `WpHttpKernel` throw a `LogicException` before the controller runs, instead of ignoring a nonce the interface seems to require.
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
| Only GET, HEAD and OPTIONS skip the nonce; an invalid method override answers 403 before the kernel | test `tests/Admin/AdminRouteRegistrarTest.php` | coded |
| A method-level `#[Nonce(require: false)]` counts only in the concrete class body (a method rewritten there over a trait method included), in the registrar and in `WpHttpKernel`; a POST overridden to a safe method still needs the nonce | tests `tests/Admin/AdminRouteRegistrarTest.php`, `tests/Http/WpHttpKernelTest.php`, `tests/Http/ControllerMethodOriginTest.php` | coded |
| REST `#[Auth]`: every protective declaration applies with its own instance id, an opt-out only in the concrete class body (a class-level one only without a protective method); interface refused | test `tests/Http/WpRestKernelTest.php` | coded |
| REST `#[Middleware]` accumulates across ancestors, traits and overridden methods; interface refused | test `tests/Http/WpRestKernelTest.php` | coded |
| A required `#[Nonce]` needs an action | test `tests/Admin/AdminRouteRegistrarTest.php` | coded |
| Matching and the check use the method the kernel sees (method override, case, `HEAD`) | test `tests/Admin/AdminRouteRegistrarTest.php` | coded |
