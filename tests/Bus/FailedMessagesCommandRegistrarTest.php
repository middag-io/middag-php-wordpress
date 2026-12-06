<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Bus;

use Middag\WordPress\Bus\FailedMessagesCommandRegistrar;
use Middag\WordPress\Bus\FailedMessagesConsole;
use Middag\WordPress\Tests\Bus\Fixture\BusWiring;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ServiceLocator;

/**
 * WP-010, rule 20.
 *
 * @internal
 */
#[CoversClass(FailedMessagesCommandRegistrar::class)]
final class FailedMessagesCommandRegistrarTest extends TestCase
{
    protected function tearDown(): void
    {
        unset($GLOBALS['__wp_test_cli_commands']);
    }

    #[Test]
    public function outsideWpCliNothingIsRegistered(): void
    {
        self::assertFalse(\defined('WP_CLI'));
        self::assertFalse($this->registrar()->register());
        self::assertArrayNotHasKey('__wp_test_cli_commands', $GLOBALS);
    }

    #[Test]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function registersUnderWpCliOnly(): void
    {
        \define('WP_CLI', true);

        self::assertTrue($this->registrar()->register());
        self::assertArrayHasKey('acme failed', $GLOBALS['__wp_test_cli_commands']);
        self::assertSame('acme failed', $this->registrar()->commandName());
    }

    private function registrar(): FailedMessagesCommandRegistrar
    {
        $wiring = new BusWiring();

        return new FailedMessagesCommandRegistrar(new FailedMessagesConsole('failed', new ServiceLocator([]), $wiring->bus, $wiring->dispatcher), 'acme');
    }
}
