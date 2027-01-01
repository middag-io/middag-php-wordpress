<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Runtime;

use ArrayObject;
use Middag\Framework\Cache\CacheBindings;
use Middag\Framework\Database\Contract\TransactionManagerInterface;
use Middag\Framework\Database\Contract\VersionTrackerInterface;
use Middag\Framework\Filesystem\Contract\FilesystemInterface;
use Middag\Framework\Kernel\Container\HostVisibilityPass;
use Middag\Framework\Kernel\Contract\HostComponentContextInterface;
use Middag\Framework\Observability\RequestId;
use Middag\Framework\Translation\Resolver\ViolationKeyMap;
use Middag\Framework\Translation\TranslationProbeInterface;
use Middag\WordPress\Cache\WpObjectCacheAdapter;
use Middag\WordPress\Database\WpTableNames;
use Middag\WordPress\Database\WpTransactionManager;
use Middag\WordPress\Filesystem\WpPrivateFilesystem;
use Middag\WordPress\Http\Client\WpHttpClientFactory;
use Middag\WordPress\Mail\WpMailTransport;
use Middag\WordPress\Persistence\VersionTracker;
use Middag\WordPress\Runtime\WpBootstrap;
use Middag\WordPress\Runtime\WpComponentContext;
use Middag\WordPress\Runtime\WpPluginOptions;
use Middag\WordPress\Tests\Runtime\Fixture\DumpKernel;
use Middag\WordPress\Translation\WpTranslator;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * WP-012 rule 2 and WP-006 rule 7: `WpBootstrap::configure()` binds the host
 * pieces of the infrastructure ports from the plugin's options, every
 * definition dumpable.
 *
 * @internal
 */
final class WpBootstrapInfrastructureBindingsTest extends DumpTestCase
{
    private const array PIECES = [
        TransportInterface::class,
        HttpClientInterface::class,
        TranslatorInterface::class,
        TranslationProbeInterface::class,
        ViolationKeyMap::class,
        CacheBindings::SERVICE_ID,
        WpTableNames::class,
        VersionTrackerInterface::class,
        FilesystemInterface::class,
        TransactionManagerInterface::class,
    ];

    protected function tearDown(): void
    {
        DumpKernel::$change = null;
        parent::tearDown();
    }

    #[Test]
    public function bindsTheHostPiecesFromThePluginOptions(): void
    {
        $builder = $this->configured(new WpPluginOptions('/srv/plugins/acme/acme.php', 'acme', 'acme_shop_', cacheGroup: 'acme_cache', textDomain: 'acme-text', privateDirectory: '/srv/private/acme'));

        self::assertSame(WpMailTransport::class, $builder->findDefinition(TransportInterface::class)->getClass());
        self::assertSame([WpHttpClientFactory::class, 'create'], $builder->findDefinition(HttpClientInterface::class)->getFactory());
        self::assertEquals([new Reference(RequestId::class)], $builder->findDefinition(HttpClientInterface::class)->getArguments());
        self::assertSame(WpTranslator::class, $builder->findDefinition(TranslatorInterface::class)->getClass());
        self::assertEquals([new Reference(HostComponentContextInterface::class), 'acme-text'], \array_slice($builder->findDefinition(TranslatorInterface::class)->getArguments(), 0, 2));
        self::assertSame(TranslatorInterface::class, (string) $builder->getAlias(TranslationProbeInterface::class));
        self::assertSame(WpObjectCacheAdapter::class, $builder->findDefinition(CacheBindings::SERVICE_ID)->getClass());
        self::assertSame(['acme_cache'], $builder->findDefinition(CacheBindings::SERVICE_ID)->getArguments());
        self::assertEquals([new Reference(WpBootstrap::WPDB_ID), 'acme_shop_'], $builder->findDefinition(WpTableNames::class)->getArguments());
        self::assertSame(VersionTracker::class, $builder->findDefinition(VersionTrackerInterface::class)->getClass());
        self::assertSame(['acme_shop_schema_version'], $builder->findDefinition(VersionTrackerInterface::class)->getArguments());
        self::assertSame(WpPrivateFilesystem::class, $builder->findDefinition(FilesystemInterface::class)->getClass());
        self::assertSame(['acme', '/srv/private/acme', '/srv/plugins/acme'], $builder->findDefinition(FilesystemInterface::class)->getArguments());
        self::assertSame(WpTransactionManager::class, $builder->findDefinition(TransactionManagerInterface::class)->getClass());
        self::assertSame('acme', $builder->findDefinition(TransactionManagerInterface::class)->getArguments()[2] ?? null);

        // The container of a plugin with these pieces in use compiles and dumps.
        DumpKernel::$change = static function (ContainerBuilder $builder): void {
            $builder->register('dumped.infrastructure', ArrayObject::class)
                ->setArguments([array_map(static fn (string $id): Reference => new Reference($id), self::PIECES)])
                ->addTag(HostVisibilityPass::HOST_ENTRY_TAG);
        };

        DumpKernel::init();

        $files = $this->dumpFiles();
        self::assertCount(1, $files);
        $dump = (string) file_get_contents($files[0]);

        foreach ([WpMailTransport::class, WpTranslator::class, WpObjectCacheAdapter::class, WpTableNames::class, VersionTracker::class, WpPrivateFilesystem::class, WpTransactionManager::class, ViolationKeyMap::class] as $class) {
            self::assertStringContainsString('\\' . $class, $dump, $class . ' is not in the dump.');
        }

        self::assertStringContainsString('WpHttpClientFactory::create(', $dump);
    }

    #[Test]
    public function bindsTheHostPiecesAndTheCacheOverTheGroupOption(): void
    {
        $builder = $this->configured(new WpPluginOptions('/srv/plugins/acme-orders/acme-orders.php', 'acme-orders', 'acme_'));

        self::assertSame(['acme_orders'], $builder->findDefinition(CacheBindings::SERVICE_ID)->getArguments(), 'The group defaults to the component name with - as _.');
        self::assertEquals([new Reference(HostComponentContextInterface::class), 'acme-orders'], \array_slice($builder->findDefinition(TranslatorInterface::class)->getArguments(), 0, 2), 'The text domain defaults to the component name.');

        $other = $this->configured(new WpPluginOptions('/srv/plugins/acme-orders/acme-orders.php', 'acme-orders', 'acme_', cacheGroup: 'orders', textDomain: 'acme-orders-text'));
        self::assertSame(['orders'], $other->findDefinition(CacheBindings::SERVICE_ID)->getArguments());
        self::assertEquals([new Reference(HostComponentContextInterface::class), 'acme-orders-text'], \array_slice($other->findDefinition(TranslatorInterface::class)->getArguments(), 0, 2));
    }

    private function configured(WpPluginOptions $options): ContainerBuilder
    {
        $builder = new ContainerBuilder();
        (new WpBootstrap(new WpComponentContext($options->componentName, '1.0.0', \dirname($options->pluginFile)), $options))->configure($builder);

        return $builder;
    }
}
