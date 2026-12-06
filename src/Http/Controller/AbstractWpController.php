<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Http\Controller;

use Middag\Framework\Http\Auth\CapabilityRequirement;
use Middag\Framework\Http\Contract\CapabilityRequirementAwareInterface;
use Middag\Framework\Http\Controller\AbstractController;
use Middag\WordPress\Http\CapabilityDefinitionLocator;
use Middag\WordPress\Http\Inertia\InertiaAdapter;
use Middag\WordPress\Http\RequirementResolver;
use Middag\WordPress\Http\WpHttpKernel;
use RuntimeException;

/**
 * Page-controller base for the WordPress adapter — the Inertia counterpart to
 * the REST-only {@see AbstractWpRestController}.
 *
 * Extends the framework {@see AbstractController} (so it inherits the full
 * ControllerInterface surface plus the redirect/flash/response
 * helpers) and adds the two things the framework base leaves to the host:
 *
 * - `render()` — delegates to the per-request {@see InertiaAdapter} resolved
 *   from the container, so a controller calls `$this->render('Component', $props)`
 *   instead of wiring Inertia by hand.
 * - the auth gate — `setRequireLogin()` / `setRequireCapabilities()` mapped onto
 *   WordPress's own functions, and the rich #[Auth] requirements
 *   (`setRequireCapabilityRequirements()`), each checked with the object id of
 *   the declaration that brought it.
 *
 * It deliberately carries NO Moodle-only concerns (sesskey, context objects,
 * page layout/heading/navbar). REST stays on its own base: the WP REST
 * lifecycle (register_rest_route + permission_callback over WP_REST_Request)
 * does not match the kernel request → handle() cycle, so the two bases do not
 * share an inheritance chain (see the adapter's first ADR).
 *
 * @api
 */
abstract class AbstractWpController extends AbstractController implements CapabilityRequirementAwareInterface
{
    /** Set while {@see WpHttpKernel} applies the route's #[Auth]: checks wait for the requirements. */
    private bool $collectingRouteAuth = false;

    /** @var array<int, string> String-surface capabilities collected for the route */
    private array $routeCapabilities = [];

    /** Instance id of the joined string surface, only for string capabilities no requirement covers. */
    private int $routeInstanceId = 0;

    /** @var list<CapabilityRequirement> Rich requirements collected for the route */
    private array $routeRequirements = [];

    /**
     * Require an authenticated WordPress user; unauthenticated visitors are sent
     * to the login screen (WordPress's `auth_redirect()` halts and redirects).
     */
    public function setRequireLogin(): void
    {
        if (!\is_user_logged_in()) {
            \auth_redirect();
        }
    }

    /**
     * Require every listed capability of the current user, or halt with a 403.
     *
     * WordPress has no Moodle-style context/instance model. The mapping:
     * - `$instanceId > 0` → `current_user_can($cap, $instanceId)`, i.e. the id is
     *   passed as the meta-capability object id WordPress resolves via
     *   `map_meta_cap` (e.g. `current_user_can('edit_post', 123)`).
     * - `$instanceId === 0` → `current_user_can($cap)`, a global capability check.
     * - `$context` (string) has no native WordPress equivalent and is advisory
     *   only; it is accepted for cross-adapter signature parity and ignored here.
     *
     * Called directly, the check runs at once. While {@see WpHttpKernel}
     * applies the route's #[Auth], this is the joined string surface, whose
     * single instance id is the nearest declaration's: the capabilities are
     * then collected and checked by {@see self::completeRouteAuthorization()},
     * each one a requirement covers with that requirement's own object id.
     *
     * @param array<int, string> $capabilities
     */
    public function setRequireCapabilities(array $capabilities, string $context = 'system', int $instanceId = 0): void
    {
        if ($this->collectingRouteAuth) {
            $this->routeCapabilities = [...$this->routeCapabilities, ...$capabilities];
            $this->routeInstanceId = $instanceId;

            return;
        }

        foreach ($capabilities as $capability) {
            $this->requireCapability($capability, $instanceId);
        }
    }

    /**
     * Require every rich #[Auth] requirement of the current user, or halt with
     * a 403.
     *
     * Each requirement is checked with its own meta-capability object id: the
     * requirement's `instanceid` option, else its definition's, else the
     * instance id of the #[Auth] declaration that brought it (its declaration
     * scope; a declaration that sets none is a global check). A requirement
     * without a declaration scope (not from the kernel's join, e.g. set by
     * the action itself) and without an `instanceid` option is a global
     * check: it never takes another declaration's instance id. An
     * `instanceid` of 0 is a global check too. A requirement whose capability or
     * object id cannot be resolved is denied, never skipped. The `contextlevel`
     * of every source is advisory here, like `$context` above.
     *
     * Called directly, the check runs at once; while {@see WpHttpKernel}
     * applies the route's #[Auth], the requirements are checked by
     * {@see self::completeRouteAuthorization()}.
     *
     * @param list<CapabilityRequirement> $requirements
     */
    public function setRequireCapabilityRequirements(array $requirements): void
    {
        if ($this->collectingRouteAuth) {
            $this->routeRequirements = [...$this->routeRequirements, ...$requirements];

            return;
        }

        $this->checkRequirements($requirements);
    }

    /**
     * Start collecting the route's #[Auth] checks instead of running them.
     *
     * @internal called by {@see WpHttpKernel} before the framework applies #[Auth]
     */
    final public function beginRouteAuthorization(): void
    {
        $this->collectingRouteAuth = true;
        $this->routeCapabilities = [];
        $this->routeInstanceId = 0;
        $this->routeRequirements = [];
    }

    /**
     * Stop collecting and run the collected checks: every requirement with its
     * own object id, then every string-surface capability no requirement
     * covered, with the string surface's instance id. Idempotent: a second
     * call finds nothing collected.
     *
     * @internal called by {@see WpHttpKernel} once the framework applied #[Auth]
     */
    final public function completeRouteAuthorization(): void
    {
        $this->collectingRouteAuth = false;

        $requirements = $this->routeRequirements;
        $capabilities = $this->routeCapabilities;
        $instanceId = $this->routeInstanceId;
        $this->routeRequirements = [];
        $this->routeCapabilities = [];
        $this->routeInstanceId = 0;

        $covered = $this->checkRequirements($requirements);

        foreach (array_diff($capabilities, $covered) as $capability) {
            $this->requireCapability($capability, $instanceId);
        }
    }

    /**
     * The services this base reads, beside the framework base's: the Inertia
     * adapter and the capability definitions, both from the subscribed
     * locator, never from the full container.
     *
     * @return array<string, string>
     */
    public static function getSubscribedServices(): array
    {
        return array_merge(parent::getSubscribedServices(), [
            InertiaAdapter::class => '?' . InertiaAdapter::class,
            CapabilityDefinitionLocator::class => '?' . CapabilityDefinitionLocator::class,
        ]);
    }

    /**
     * Render an Inertia component through the container-bound adapter.
     *
     * @param array<string, mixed> $props
     */
    protected function render(string $component, array $props = []): void
    {
        $this->inertia()->render($component, $props);
    }

    /**
     * @param list<CapabilityRequirement> $requirements
     *
     * @return list<string> the capabilities the requirements checked
     */
    private function checkRequirements(array $requirements): array
    {
        $checked = [];

        foreach ($requirements as $requirement) {
            $definition = RequirementResolver::definitionOf($requirement, $this->capabilityDefinitions());
            $capability = RequirementResolver::capabilityOf($requirement, $definition);
            $scope = $requirement->declarationScope();
            $fallback = $scope->instanceId ?? 0;
            $objectId = RequirementResolver::objectIdOf($requirement, $definition, $fallback);

            if ($capability === null || $objectId === null) {
                $this->deny();
            }

            $this->requireCapability($capability, $objectId);
            $checked[] = $capability;
        }

        return $checked;
    }

    private function requireCapability(string $capability, int $instanceId): void
    {
        $allowed = $instanceId > 0
            ? \current_user_can($capability, $instanceId)
            : \current_user_can($capability);

        if (!$allowed) {
            $this->deny();
        }
    }

    private function deny(): never
    {
        \wp_die(
            'You do not have permission to access this page.',
            '',
            ['response' => 403],
        );
    }

    private function capabilityDefinitions(): ?CapabilityDefinitionLocator
    {
        $definitions = $this->container()->get(CapabilityDefinitionLocator::class);

        return $definitions instanceof CapabilityDefinitionLocator ? $definitions : null;
    }

    /**
     * The per-request Inertia adapter, from the subscribed locator.
     */
    private function inertia(): InertiaAdapter
    {
        $adapter = $this->container()->get(InertiaAdapter::class);

        if (!$adapter instanceof InertiaAdapter) {
            throw new RuntimeException('No InertiaAdapter is bound in the container; cannot render a page.');
        }

        return $adapter;
    }
}
