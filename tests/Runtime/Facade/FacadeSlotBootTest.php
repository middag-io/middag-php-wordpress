<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Runtime\Facade;

use LogicException;
use Middag\Framework\Kernel\Facade\HookFacade;
use Middag\WordPress\Exception\KernelBootException;
use Middag\WordPress\Runtime\WpFacadeLoader;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Tests\Fixture\Slotless\SlotlessFacade;
use Middag\WordPress\Tests\Runtime\Fixture\AcmeFacade;
use Middag\WordPress\Tests\Runtime\Fixture\AcmeKernel;
use Middag\WordPress\Tests\Runtime\Fixture\BareHookFacadeKernel;
use Middag\WordPress\Tests\Runtime\Fixture\DefaultSlotKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Container;
use Throwable;

/**
 * WP-011, "Facades": a facade class on the default slot is refused at the
 * first boot, read with `AbstractFacade::slotOf()`; an occupied product slot
 * is replaced with a warning.
 *
 * @internal
 */
#[CoversClass(WpFacadeLoader::class)]
#[CoversClass(WpKernel::class)]
final class FacadeSlotBootTest extends TestCase
{
    private string $log = '';

    private false|string $originalLog = false;

    protected function setUp(): void
    {
        WpKernel::resetAll();
        $log = tempnam(sys_get_temp_dir(), 'slot');
        self::assertIsString($log);
        $this->log = $log;
        $this->originalLog = ini_set('error_log', $log);
    }

    protected function tearDown(): void
    {
        ini_set('error_log', (string) $this->originalLog);
        @unlink($this->log);
        WpKernel::resetAll();
    }

    #[Test]
    public function aProductOnTheDefaultFacadeSlotIsRefusedAtBoot(): void
    {
        $cause = $this->bootFailure(DefaultSlotKernel::class);

        self::assertInstanceOf(LogicException::class, $cause);
        self::assertStringContainsString(SlotlessFacade::class, $cause->getMessage());
        self::assertStringContainsString(DefaultSlotKernel::class, $cause->getMessage());
    }

    #[Test]
    public function aHookFacadeWithoutSubclassIsRefusedAtBoot(): void
    {
        $cause = $this->bootFailure(BareHookFacadeKernel::class);

        self::assertInstanceOf(LogicException::class, $cause);
        self::assertStringContainsString(HookFacade::class, $cause->getMessage());
        self::assertStringContainsString(BareHookFacadeKernel::class, $cause->getMessage());
    }

    #[Test]
    public function anOccupiedSlotIsReplacedWithAWarning(): void
    {
        $previous = new Container();
        AcmeFacade::setFacadeContainer($previous);

        AcmeKernel::init();

        // The boot is not refused: the kernel stands and the framework warns.
        self::assertSame('acme', AcmeKernel::get(AcmeKernel::MARKER)->product ?? null);
        self::assertStringContainsString('already held another container', (string) file_get_contents($this->log));
    }

    /**
     * @param class-string<WpKernel> $kernel
     */
    private function bootFailure(string $kernel): ?Throwable
    {
        $kernel::init();

        try {
            $kernel::get('anything');
        } catch (KernelBootException $kernelBootException) {
            return $kernelBootException->getPrevious();
        }

        self::fail('The boot must fail.');
    }
}
