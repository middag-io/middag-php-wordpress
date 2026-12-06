<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Runtime;

use LogicException;
use Middag\WordPress\Exception\KernelBootException;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Tests\Runtime\Fixture\AcmeKernel;
use Middag\WordPress\Tests\Runtime\Fixture\OtherKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * @internal
 */
#[CoversClass(WpKernel::class)]
final class KernelSlotPerProductTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['__wp_test_actions'] = [];
        WpKernel::resetAll();
    }

    protected function tearDown(): void
    {
        WpKernel::resetAll();
        unset($GLOBALS['__wp_test_actions']);
    }

    #[Test]
    public function twoProductKernelsKeepTheirOwnInstance(): void
    {
        AcmeKernel::init();
        OtherKernel::init();

        $acme = AcmeKernel::get(WpKernel::class);
        $other = OtherKernel::get(WpKernel::class);

        self::assertInstanceOf(AcmeKernel::class, $acme);
        self::assertInstanceOf(OtherKernel::class, $other);
        self::assertNotSame(AcmeKernel::container(), OtherKernel::container());
        self::assertSame('acme', $acme->component()->componentName());
        self::assertSame('other', $other->component()->componentName());
        self::assertSame('1.2.3', $acme->component()->assetVersion());
    }

    #[Test]
    public function aStaticEntryNeverReadsAnotherProductsKernel(): void
    {
        AcmeKernel::init();

        $marker = AcmeKernel::get(AcmeKernel::MARKER);
        self::assertInstanceOf(stdClass::class, $marker);
        self::assertSame('acme', $marker->product);

        // The other product has not booted: it never falls back to the booted one.
        try {
            OtherKernel::container();
            self::fail("A product that has not booted must not answer with another product's container.");
        } catch (KernelBootException $kernelBootException) {
            self::assertSame(OtherKernel::class, $kernelBootException->kernelClass);
        }

        OtherKernel::init();
        $otherMarker = OtherKernel::get(AcmeKernel::MARKER);
        self::assertInstanceOf(stdClass::class, $otherMarker);
        self::assertSame('other', $otherMarker->product);
        self::assertSame($marker, AcmeKernel::get(AcmeKernel::MARKER));
    }

    #[Test]
    #[DataProvider('staticEntries')]
    public function aStaticEntryOnTheBaseClassThrows(string $entry): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('call the entry on the product kernel class');

        match ($entry) {
            'init' => WpKernel::init(),
            'container' => WpKernel::container(),
            'get' => WpKernel::get(WpKernel::class),
            'dispatch' => WpKernel::dispatch(new stdClass()),
            'swap' => WpKernel::swap('id', new stdClass()),
            'activate' => WpKernel::activate(),
            'deactivate' => WpKernel::deactivate(),
            'uninstall' => WpKernel::uninstall(),
        };
    }

    /**
     * @return array<string, array{string}>
     */
    public static function staticEntries(): array
    {
        $entries = ['init', 'container', 'get', 'dispatch', 'swap', 'activate', 'deactivate', 'uninstall'];

        return array_combine($entries, array_map(static fn (string $entry): array => [$entry], $entries));
    }
}
