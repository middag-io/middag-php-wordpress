<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Bus;

use Closure;
use Middag\Framework\Bus\Transport\DurableFailureTransportFactoryInterface;
use Middag\WordPress\Exception\WordPressConfigurationException;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Symfony\Component\Messenger\Transport\TransportInterface;
use wpdb;

/**
 * The factory of the DSN `wp-failure://default?table=<name>` (WP-010,
 * rule 15). `<name>` is the table after the site prefix. The transport it
 * creates is the one the failure transport locator holds, so every
 * `messenger:failed:*` command reads rows it claims (rule 16). It is a
 * durable failure transport factory of the framework's contract, with the
 * scheme `wp-failure://`.
 *
 * @internal
 *
 * @implements DurableFailureTransportFactoryInterface<WpFailureTransport>
 */
final readonly class WpFailureTransportFactory implements DurableFailureTransportFactoryInterface
{
    public const string SCHEME = 'wp-failure://';

    /**
     * @param Closure(): wpdb $wpdb
     */
    public function __construct(
        private Closure $wpdb,
        private LoggerInterface $logger,
    ) {}

    public static function durableScheme(): string
    {
        return self::SCHEME;
    }

    public function supports(string $dsn, array $options): bool
    {
        return str_starts_with($dsn, self::SCHEME);
    }

    /**
     * @param array<string, mixed> $options
     *
     * @throws WordPressConfigurationException for a missing or invalid table, another host or anything else in the DSN, or any option
     */
    public function createTransport(string $dsn, array $options, SerializerInterface $serializer): TransportInterface
    {
        WpActionSchedulerTransportFactory::transportName($options);

        return new WpFailureTransport(($this->wpdb)(), self::table($dsn), $serializer, $this->logger);
    }

    /**
     * The table of a failure DSN.
     *
     * @throws WordPressConfigurationException when the DSN is not `wp-failure://default?table=<name>`
     */
    public static function table(string $dsn): string
    {
        $prefix = self::SCHEME . 'default?table=';

        if (!str_starts_with($dsn, $prefix)) {
            throw new WordPressConfigurationException(sprintf('The failure transport takes the DSN "%s<name>"; "%s" given.', $prefix, $dsn));
        }

        $table = substr($dsn, \strlen($prefix));
        WpFailureTable::assertName($table);

        return $table;
    }
}
