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
use Middag\Framework\Kernel\Contract\FacadeLoaderInterface;
use Middag\WordPress\Runtime\WpFacadeLoader;
use Middag\WordPress\Tests\Fixture\Acme\GreeterFacade;
use Middag\WordPress\Tests\Fixture\Other\GreeterFacade as OtherGreeterFacade;
use Middag\WordPress\Tests\Runtime\Fixture\AcmeFacade;
use Middag\WordPress\Tests\Runtime\Fixture\AcmeHookFacade;
use Middag\WordPress\Tests\Runtime\Fixture\AcmeKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * WP-011, "Facades": the loader checks every facade class and returns each
 * once, keyed by its short name, the product's hook facade included.
 *
 * @internal
 */
#[CoversClass(WpFacadeLoader::class)]
final class WpFacadeLoaderTest extends TestCase
{
    #[Test]
    public function itIsTheFrameworkFacadeLoaderPort(): void
    {
        self::assertInstanceOf(FacadeLoaderInterface::class, $this->loader([]));
    }

    #[Test]
    public function everyClassIsReturnedOnceByShortNameWithTheHookFacadeLast(): void
    {
        $loader = $this->loader([GreeterFacade::class, AcmeHookFacade::class, GreeterFacade::class]);

        self::assertSame(
            ['GreeterFacade' => GreeterFacade::class, 'AcmeHookFacade' => AcmeHookFacade::class],
            $loader->getDefinitions(),
        );
        self::assertSame(['AcmeHookFacade' => AcmeHookFacade::class], $this->loader([])->getDefinitions());
    }

    #[Test]
    public function twoFacadesWithOneShortNameAreRefusedNamingBoth(): void
    {
        $loader = $this->loader([GreeterFacade::class, OtherGreeterFacade::class]);

        try {
            $loader->getDefinitions();
            self::fail('Two facades with one short name must be refused.');
        } catch (LogicException $logicException) {
            self::assertStringContainsString(GreeterFacade::class, $logicException->getMessage());
            self::assertStringContainsString(OtherGreeterFacade::class, $logicException->getMessage());
            self::assertStringContainsString(AcmeKernel::class, $logicException->getMessage());
            self::assertStringContainsString('"GreeterFacade"', $logicException->getMessage());
        }
    }

    #[Test]
    public function aClassThatIsNotAFacadeIsRefusedNamingTheKernelAndTheClass(): void
    {
        $loader = $this->loader([stdClass::class]);

        try {
            $loader->getDefinitions();
            self::fail('A class that is not a facade must be refused.');
        } catch (LogicException $logicException) {
            self::assertStringContainsString(stdClass::class, $logicException->getMessage());
            self::assertStringContainsString(AcmeKernel::class, $logicException->getMessage());
        }
    }

    #[Test]
    public function loadRunsTheSameCheck(): void
    {
        $this->expectException(LogicException::class);

        $this->loader([stdClass::class])->load();
    }

    /**
     * @param list<class-string> $facades
     */
    private function loader(array $facades): WpFacadeLoader
    {
        // @phpstan-ignore argument.type
        return new WpFacadeLoader(AcmeKernel::class, AcmeFacade::class, AcmeHookFacade::class, $facades);
    }
}
