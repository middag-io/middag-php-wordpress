<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Cache;

use Middag\WordPress\Cache\WpObjectCacheAdapter;
use Middag\WordPress\Exception\WordPressAdapterException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionParameter;
use Symfony\Component\Cache\Adapter\AbstractAdapter;

/**
 * @internal
 */
#[CoversClass(WpObjectCacheAdapter::class)]
final class WpObjectCacheAdapterConstructionTest extends TestCase
{
    #[Test]
    public function requiresAGroupAndIsBoundByTheConsumer(): void
    {
        $reflection = new ReflectionClass(WpObjectCacheAdapter::class);

        // The adapter is an AbstractAdapter with a public constructor of exactly four parameters
        // and no clock or closure seam.
        self::assertTrue($reflection->isFinal());
        self::assertTrue($reflection->isSubclassOf(AbstractAdapter::class));
        $constructor = $reflection->getConstructor();
        self::assertNotNull($constructor);
        self::assertTrue($constructor->isPublic());
        self::assertSame(
            ['group', 'namespace', 'defaultLifetime', 'noExpiryTransientLifetime'],
            array_map(static fn (ReflectionParameter $p): string => $p->getName(), $constructor->getParameters()),
        );
        self::assertSame(
            ['string', 'string', 'int', 'int'],
            array_map(static fn (ReflectionParameter $p): string => (string) $p->getType(), $constructor->getParameters()),
        );

        // A well-formed group builds the pool.
        self::assertInstanceOf(AbstractAdapter::class, new WpObjectCacheAdapter('acme'));
        self::assertInstanceOf(AbstractAdapter::class, new WpObjectCacheAdapter(str_repeat('a', 40)));
    }

    #[Test]
    #[DataProvider('badGroups')]
    public function aMalformedGroupThrowsAtConstructionAndNeverFallsBackToMemory(string $group): void
    {
        $this->expectException(WordPressAdapterException::class);

        new WpObjectCacheAdapter($group);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function badGroups(): iterable
    {
        yield 'empty' => [''];

        yield 'upper case' => ['Acme'];

        yield 'dash' => ['acme-cache'];

        yield 'space' => ['acme cache'];

        yield 'colon' => ['acme:cache'];

        yield 'too long' => [str_repeat('a', 41)];

        yield 'trailing newline' => ["acme\n"];
    }
}
