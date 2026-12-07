<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Runtime\Fixture;

use Middag\Framework\Bus\DependencyInjection\MessengerOptions;
use Middag\Framework\Cache\CacheBindings;
use Middag\Framework\Database\Contract\VersionTrackerInterface;
use Middag\Framework\Filesystem\Contract\FilesystemInterface;
use Middag\Framework\Http\Contract\ExceptionRendererInterface;
use Middag\Framework\Logging\Contract\ActorResolverInterface;
use Middag\Framework\Logging\Contract\OriginResolverInterface;
use Middag\WordPress\Database\WpTableNames;
use Middag\WordPress\Runtime\WpKernel;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Shared fixture base: the slots and options a test plugin does not care about.
 *
 * @internal
 */
abstract class FixturePluginKernel extends WpKernel
{
    public const string PLUGIN_FILE = __DIR__ . '/acme-fixture.php';

    /**
     * The infrastructure ends a two-plugin test reads by id: each plugin's
     * own translator, cache pool, table names, version tracker, store and
     * mail transport (WP-012 rule 1).
     *
     * @var list<string>
     */
    public const array INFRASTRUCTURE_ENTRIES = [
        TranslatorInterface::class,
        CacheBindings::SERVICE_ID,
        WpTableNames::class,
        VersionTrackerInterface::class,
        FilesystemInterface::class,
        TransportInterface::class,
    ];

    /** The logging parts of a plugin's container (WP-009, rule 10), read by the isolation test. */
    public const array LOGGING_ENTRIES = [
        ActorResolverInterface::class,
        OriginResolverInterface::class,
        ExceptionRendererInterface::class,
    ];

    protected static function facadeBase(): string
    {
        return FixtureFacade::class;
    }

    protected static function hookFacade(): string
    {
        return FixtureHookFacade::class;
    }

    protected static function modelBase(): string
    {
        return FixtureModel::class;
    }

    protected static function messengerOptions(): MessengerOptions
    {
        return new MessengerOptions();
    }

    protected static function moduleDirectories(): array
    {
        return [];
    }

    protected function wire(): void {}
}
