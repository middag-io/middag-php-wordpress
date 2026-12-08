<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Privacy;

use Closure;
use LogicException;
use Middag\WordPress\Http\WpSurface;
use Middag\WordPress\Privacy\Contract\PersonalDataProviderInterface;
use Middag\WordPress\Security\WpCallbackGate;
use Middag\WordPress\Support\PrivacySupport;
use WP_Error;

/**
 * Wires host-supplied {@see PersonalDataProviderInterface} providers into the
 * WordPress personal-data export and erasure flows.
 *
 * The registrar is the only place that touches the WordPress privacy filters
 * (through {@see PrivacySupport}). It contributes one exporter entry and one
 * eraser entry per registered provider; when WordPress dispatches a request for
 * a given email + page it routes the call back to the owning provider. The
 * provider logic stays fully pluggable and OSS-clean — plugin packages
 * register against the contract without importing anything beyond this contract.
 *
 * An exporter and an eraser are user callbacks (WP-008, rule 24): the
 * provider's `export()` and `erase()` are the named domain actions, each with
 * its own `#[Auth(capabilities: [...])]`, and the registrar asks
 * {@see WpCallbackGate::isGranted()} before it calls them. WordPress already
 * checks its own privacy capability and nonce before it calls the callback;
 * the gate adds the plugin's capability. On a refusal the exporter and the
 * eraser return a `WP_Error`, which WordPress sends as the error of the
 * request: the export fails visibly instead of looking complete without the
 * provider's data, and the eraser removes nothing and never reports a page
 * done. A provider method without
 * a capability is the gate's `LogicException` at every call.
 *
 * @api
 */
final class PrivacyRegistrar
{
    /**
     * The providers and the provider factories, in the order they were added.
     *
     * @var list<Closure(): PersonalDataProviderInterface|PersonalDataProviderInterface>
     */
    private array $entries = [];

    /**
     * The providers by key, resolved once when the first privacy filter runs.
     *
     * @var null|array<string, PersonalDataProviderInterface>
     */
    private ?array $providers = null;

    public function __construct(
        private readonly WpCallbackGate $gate,
    ) {}

    /**
     * Register a provider. Later registrations under the same key win, keeping
     * the WordPress exporter/eraser keyspace unique.
     */
    public function addProvider(PersonalDataProviderInterface $provider): void
    {
        $this->entries[] = $provider;
        $this->providers = null;
    }

    /**
     * Register a provider that is built only when WordPress asks for the
     * privacy exporters or erasers, so a request that never opens the privacy
     * tools never builds it: `$registrar->addProviderFactory(static fn () =>
     * Kernel::get(OrderPrivacy::class))`. The factory runs once, inside the
     * first of the two filters, and the gate applies to its provider as to
     * any other. Keys follow the order of registration, as with
     * {@see addProvider()}: a later registration under the same key wins.
     *
     * @param Closure(): PersonalDataProviderInterface $factory
     */
    public function addProviderFactory(Closure $factory): void
    {
        $this->entries[] = $factory;
        $this->providers = null;
    }

    /**
     * Hook the registered providers onto the WordPress privacy filters.
     *
     * Safe to call when no providers are registered (the filter callbacks then
     * return the running registry unchanged).
     */
    public function register(): void
    {
        PrivacySupport::registerExporters([$this, 'collectExporters']);
        PrivacySupport::registerErasers([$this, 'collectErasers']);
    }

    /**
     * Optionally suggest privacy-policy copy for the site's Privacy Policy
     * Guide. Kept separate from {@see register()} so callers opt in explicitly
     * (it is meant for the `admin_init` hook).
     */
    public function addPrivacyPolicyContent(string $pluginName, string $policyText): void
    {
        PrivacySupport::addPrivacyPolicyContent($pluginName, $policyText);
    }

    /**
     * The keys of all registered providers.
     *
     * @return array<int, string>
     */
    public function getRegisteredKeys(): array
    {
        return array_keys($this->providers());
    }

    /**
     * Filter callback for `wp_privacy_personal_data_exporters`: append one
     * exporter entry per registered provider.
     *
     * The entry's callback runs the provider's export only on a grant of its
     * `export` action and returns a `WP_Error` otherwise, so the export fails
     * visibly instead of completing without the provider's data.
     *
     * @param array<string, array{exporter_friendly_name: string, callback: callable}> $exporters
     *
     * @return array<string, array{exporter_friendly_name: string, callback: callable}>
     */
    public function collectExporters(array $exporters): array
    {
        foreach ($this->providers() as $key => $provider) {
            $exporters[$key] = [
                'exporter_friendly_name' => $provider->label(),
                'callback' => fn (string $email, int $page = 1): array|WP_Error => $this->gate->isGranted($provider, 'export', WpSurface::Admin)
                    ? $provider->export($email, $page)
                    : new WP_Error('forbidden', 'Sorry, you are not allowed to export this personal data.', ['status' => 403]),
            ];
        }

        return $exporters;
    }

    /**
     * Filter callback for `wp_privacy_personal_data_erasers`: append one eraser
     * entry per registered provider.
     *
     * The entry's callback runs the provider's erase only on a grant of its
     * `erase` action and returns a `WP_Error` otherwise, so the erasure fails
     * closed instead of reporting a page done.
     *
     * @param array<string, array{eraser_friendly_name: string, callback: callable}> $erasers
     *
     * @return array<string, array{eraser_friendly_name: string, callback: callable}>
     */
    public function collectErasers(array $erasers): array
    {
        foreach ($this->providers() as $key => $provider) {
            $erasers[$key] = [
                'eraser_friendly_name' => $provider->label(),
                'callback' => fn (string $email, int $page = 1): array|WP_Error => $this->gate->isGranted($provider, 'erase', WpSurface::Admin)
                    ? $provider->erase($email, $page)
                    : new WP_Error('forbidden', 'Sorry, you are not allowed to erase this personal data.', ['status' => 403]),
            ];
        }

        return $erasers;
    }

    /**
     * @return array<string, PersonalDataProviderInterface>
     *
     * @throws LogicException when a factory returns something that is not a provider
     */
    private function providers(): array
    {
        if ($this->providers !== null) {
            return $this->providers;
        }

        $providers = [];

        foreach ($this->entries as $entry) {
            $provider = $entry instanceof Closure ? $entry() : $entry;

            if (!$provider instanceof PersonalDataProviderInterface) {
                throw new LogicException(sprintf('A privacy provider factory returned %s, not a %s.', get_debug_type($provider), PersonalDataProviderInterface::class));
            }

            $providers[$provider->key()] = $provider;
        }

        return $this->providers = $providers;
    }
}
