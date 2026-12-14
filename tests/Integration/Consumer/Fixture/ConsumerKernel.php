<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Consumer\Fixture;

use Middag\WordPress\Admin\AdminPageFallbackInterface;
use Middag\WordPress\Admin\AdminRouteRegistrar;
use Middag\WordPress\Runtime\WpPluginOptions;
use Middag\WordPress\Security\CapabilityRegistrar;
use Middag\WordPress\Security\WpCapabilityMap;
use Middag\WordPress\Tests\Http\RecordingEmitter;
use Middag\WordPress\Tests\Runtime\Fixture\FixturePluginKernel;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * A plugin wired the way the WordPress consumers wire theirs: a capability
 * registrar whose declared capabilities are the map's own, an admin menu
 * with a fallback for the paths no route matches, and a privacy provider
 * the registrar builds from a factory. The admin entry emits into a
 * recording emitter, so the test reads what it sent.
 *
 * @internal
 */
final class ConsumerKernel extends FixturePluginKernel
{
    public const string COMPONENT = 'consumer-it';

    /** The capability map: domain key => the WordPress capability the plugin grants. */
    public const array CAPABILITIES = [
        'notes.manage' => 'consumer_it_manage_notes',
        'privacy.export' => 'consumer_it_export_notes',
    ];

    /** What the capability registrar grants, by role. */
    public const array CAPABILITIES_BY_ROLE = [
        'administrator' => ['consumer_it_manage_notes', 'consumer_it_export_notes'],
        'editor' => ['consumer_it_manage_notes'],
    ];

    public const string EMITTER_ID = 'test.consumer_it_emitter';

    public static function capabilities(): CapabilityRegistrar
    {
        return new CapabilityRegistrar(self::CAPABILITIES_BY_ROLE);
    }

    protected static function plugin(): WpPluginOptions
    {
        return new WpPluginOptions(
            pluginFile: self::PLUGIN_FILE,
            componentName: self::COMPONENT,
            tablePrefix: 'consumer_it_',
            capabilities: new WpCapabilityMap(self::CAPABILITIES, self::capabilities()->declared()),
        );
    }

    protected static function services(ContainerBuilder $builder): void
    {
        $builder->register(ConsumerFallback::class, ConsumerFallback::class);
        $builder->setAlias(AdminPageFallbackInterface::class, ConsumerFallback::class);
        RecordingEmitter::wire($builder, AdminRouteRegistrar::class, 9, 13, self::EMITTER_ID);
    }
}
