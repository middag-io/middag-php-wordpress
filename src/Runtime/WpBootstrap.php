<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Runtime;

use InvalidArgumentException;
use Middag\Framework\Bus\Contract\UserContextResolverInterface;
use Middag\Framework\Database\Contract\ConnectionAdapterInterface;
use Middag\Framework\Database\Contract\SqlDialectInterface;
use Middag\Framework\Kernel\Contract\BootstrapInterface;
use Middag\Framework\Kernel\Contract\ConfigResolverInterface;
use Middag\Framework\Kernel\Contract\HookfileLoaderInterface;
use Middag\Framework\Kernel\Contract\MaintenanceGateInterface;
use Middag\Framework\Translation\Contract\TranslatorInterface;
use Middag\WordPress\Bus\WpUserContext;
use Middag\WordPress\Config\WpConfigResolver;
use Middag\WordPress\Database\WpdbConnectionAdapter;
use Middag\WordPress\Database\WpdbSqlDialect;
use Middag\WordPress\Database\WpSqlIdentifier;
use Middag\WordPress\Database\WpTableNames;
use Middag\WordPress\Runtime\Loader\WpHookfileLoader;
use Middag\WordPress\Translation\WpTranslator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use wpdb;

/**
 * WordPress platform bootstrap.
 *
 * Configures the DI container with WordPress-specific synthetic services and the
 * platform adapter bindings for the framework's host-bridge contracts. Called by
 * the framework ContainerFactory during init.
 *
 * Scope is the minimum-viable OSS adapter surface: config, user context,
 * translation, maintenance gate, connection/dialect, and the native hookfile
 * loader. Governed concerns (signal/outbox, async job dispatch, Item EAV) are
 * NOT wired here — they live in a non-OSS MIDDAG layer, never in the OSS adapter.
 *
 * @api
 */
final readonly class WpBootstrap implements BootstrapInterface
{
    /**
     * @param string $tablePrefix prefix of the product's own tables, after the
     *                            site's `$wpdb->prefix` (for example `acme_`):
     *                            `[a-z0-9_]+`, never empty, so the product's
     *                            tables never share a name with the site's or
     *                            another plugin's
     *
     * @throws InvalidArgumentException when the prefix is empty or malformed
     */
    public function __construct(
        private string $tablePrefix,
    ) {
        if (preg_match('/^[a-z0-9_]+$/D', $tablePrefix) !== 1) {
            throw new InvalidArgumentException(sprintf(
                'The product table prefix must match [a-z0-9_]+ and not be empty, "%s" given.',
                WpSqlIdentifier::excerpt($tablePrefix),
            ));
        }
    }

    public function configure(ContainerBuilder $builder): void
    {
        // Synthetic services — injected at runtime from WordPress globals.
        $builder->register('wordpress.wpdb', wpdb::class)->setSynthetic(true);

        // Platform adapters → framework host-bridge contracts.
        $builder->register(ConfigResolverInterface::class, WpConfigResolver::class)->setPublic(true);
        $builder->register(UserContextResolverInterface::class, WpUserContext::class)->setPublic(true);
        $builder->register(TranslatorInterface::class, WpTranslator::class)->setPublic(true);
        $builder->register(MaintenanceGateInterface::class, WpMaintenanceGate::class)->setPublic(true);

        // Database seam — $wpdb behind ConnectionAdapterInterface + dialect.
        // WpTableNames is the one place that maps a logical table to its physical
        // name (site prefix + the product prefix of this bootstrap, read on each
        // call). The adapter takes
        // it and builds its dialect from it; SqlDialectInterface resolves to that
        // same dialect, so callers share one table-name mapping.
        $builder->register(WpTableNames::class, WpTableNames::class)
            ->setArguments([new Reference('wordpress.wpdb'), $this->tablePrefix])
            ->setPublic(true);
        $builder->register(ConnectionAdapterInterface::class, WpdbConnectionAdapter::class)
            ->setArguments([new Reference('wordpress.wpdb'), new Reference(WpTableNames::class)])
            ->setPublic(true);
        $builder->register(SqlDialectInterface::class, WpdbSqlDialect::class)
            ->setFactory([new Reference(ConnectionAdapterInterface::class), 'dialect'])
            ->setPublic(true);

        // Native hookfile loader (discovers + loads the hookfiles across
        // content/theme/plugins).
        $builder->register(HookfileLoaderInterface::class, WpHookfileLoader::class)
            ->setPublic(true);
    }

    public function platform(): string
    {
        return 'wordpress';
    }

    public function getProjectRoot(): string
    {
        return '';
    }

    public function getOptions(): array
    {
        return [];
    }
}
