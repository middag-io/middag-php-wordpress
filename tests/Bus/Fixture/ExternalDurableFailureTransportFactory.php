<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Bus\Fixture;

use Middag\Framework\Bus\Transport\DurableFailureTransportFactoryInterface;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Symfony\Component\Messenger\Transport\TransportInterface;

/**
 * A failure transport factory a plugin brings, outside the adapter, that
 * declares itself durable through the framework's contract. Only the compile
 * check reads it here; its transport is a stand-in.
 *
 * @implements DurableFailureTransportFactoryInterface<InMemoryTransport>
 *
 * @internal
 */
final readonly class ExternalDurableFailureTransportFactory implements DurableFailureTransportFactoryInterface
{
    public const string SCHEME = 'example-failed://';

    public static function durableScheme(): string
    {
        return self::SCHEME;
    }

    public function createTransport(string $dsn, array $options, SerializerInterface $serializer): TransportInterface
    {
        return new InMemoryTransport($serializer);
    }

    public function supports(string $dsn, array $options): bool
    {
        return str_starts_with($dsn, self::SCHEME);
    }
}
