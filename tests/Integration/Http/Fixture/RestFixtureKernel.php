<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Http\Fixture;

use Middag\Framework\Observability\Contract\ErrorReporterInterface;
use Middag\WordPress\Http\Routing\RestRouteAttributeRegistrar;
use Middag\WordPress\Http\Routing\RestRouteRegistrar;
use Middag\WordPress\Runtime\WpBootstrap;
use Middag\WordPress\Runtime\WpPluginOptions;
use Middag\WordPress\Security\WpCapabilityMap;
use Middag\WordPress\Tests\Integration\Fixtures\RecordingErrorReporter;
use Middag\WordPress\Tests\Integration\Http\Fixture\Rest\ContainerItemsController;
use Middag\WordPress\Tests\Integration\Http\Fixture\Rest\ItemsController;
use Middag\WordPress\Tests\Integration\Http\Fixture\Rest\ListedItemsController;
use Middag\WordPress\Tests\Runtime\Fixture\FixturePluginKernel;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * A plugin booted on a real WordPress with REST routes on both registrars:
 * its controllers are discovered from `Fixture/Rest`, and its `wire()`
 * registers them on `rest_api_init`. Its logger records what the REST entry
 * logs.
 *
 * @internal
 */
final class RestFixtureKernel extends FixturePluginKernel
{
    public const string COMPONENT = 'rest-fixture';

    /** The capability map: domain key => the WordPress capability the plugin grants. */
    public const array CAPABILITIES = [
        'items.view' => 'rest_fixture_items_view',
        'items.edit' => 'rest_fixture_items_edit',
    ];

    public const string LOGGER_ID = 'test.rest_logger';

    /** The environment variable that gives the token plugin of rest-server.php its token. */
    public const string BEARER_TOKEN_ENV = 'MIDDAG_REST_FIXTURE_BEARER_TOKEN';

    /** A token with this suffix is authenticated by the token plugin but not confirmed to the plugin. */
    public const string UNCONFIRMED_SUFFIX = '.unconfirmed';

    /** A token with this suffix and a user login after it is authenticated and confirmed as that user. */
    public const string AS_USER_SUFFIX = '.as-';

    /** The cookie of the SSO plugin of rest-server.php: not a WordPress login cookie, its value a user login. */
    public const string SSO_COOKIE = 'rest_fixture_sso';

    /** Set by the token plugin of rest-server.php to the user a confirmed token authenticated. */
    public static ?int $bearerUser = null;

    /** False in rest-server.php for a request that asks for a plugin without a bearer token check. */
    public static bool $withBearerCheck = true;

    protected static function plugin(): WpPluginOptions
    {
        return new WpPluginOptions(
            pluginFile: self::PLUGIN_FILE,
            componentName: self::COMPONENT,
            tablePrefix: 'rest_fixture_',
            capabilities: new WpCapabilityMap(self::CAPABILITIES, array_values(self::CAPABILITIES)),
            bearerTokenCheck: self::$withBearerCheck ? static fn (): ?int => self::$bearerUser : null,
        );
    }

    protected static function moduleDirectories(): array
    {
        return [[__DIR__, 'Middag\WordPress\Tests\Integration\Http\Fixture\Rest\\', 'sourceDirectory' => 'Rest']];
    }

    protected static function hostEntries(): array
    {
        return [self::LOGGER_ID];
    }

    protected static function services(ContainerBuilder $builder): void
    {
        $builder->getDefinition(ItemsController::class)->addTag(WpBootstrap::REST_CONTROLLER_TAG);
        $builder->register(ErrorReporterInterface::class, RecordingErrorReporter::class);
        $builder->register(self::LOGGER_ID, RecordingLogger::class);
        $builder->setAlias(LoggerInterface::class, self::LOGGER_ID);
    }

    protected function wire(): void
    {
        $this->on('rest_api_init', static function (): void {
            $attribute = self::get(RestRouteAttributeRegistrar::class);
            $listed = self::get(RestRouteRegistrar::class);

            if ($attribute instanceof RestRouteAttributeRegistrar && $listed instanceof RestRouteRegistrar) {
                $attribute->addController(ItemsController::class);
                $attribute->register();
                $listed->addController(ListedItemsController::class);
                $listed->addController(ContainerItemsController::class);
                $listed->register();
            }
        });
    }
}
