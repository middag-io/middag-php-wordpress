<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Http\DependencyInjection;

use Middag\Framework\Http\Attribute\Auth;
use Middag\Framework\Http\Contract\CapabilityCheckerInterface;
use Middag\WordPress\Exception\KernelBootException;
use Middag\WordPress\Runtime\WpBootstrap;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Tests\Runtime\Fixture\AccessPortsKernel;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Routing\Attribute\Route;

/**
 * WP-008, rule 3: a composition that drops a port a route declares fails the
 * boot, and the failure names the route and the controller.
 *
 * @internal
 */
#[CoversNothing]
final class BootFailsOnMissingPortTest extends TestCase
{
    protected function tearDown(): void
    {
        WpKernel::resetAll();
        AccessPortsKernel::$change = null;
    }

    #[Test]
    public function theBootNamesTheRouteAndTheController(): void
    {
        AccessPortsKernel::$change = static function (ContainerBuilder $builder): void {
            $builder->register(MissingPortController::class, MissingPortController::class)
                ->addTag(WpBootstrap::REST_CONTROLLER_TAG)
                ->addTag('controller.service_arguments');
            $builder->removeDefinition(CapabilityCheckerInterface::class);
        };
        AccessPortsKernel::init();

        try {
            AccessPortsKernel::container();
            self::fail('A composition without the capability checker booted.');
        } catch (KernelBootException $kernelBootException) {
            $message = (string) $kernelBootException->getPrevious()?->getMessage();

            self::assertStringContainsString('missing_port_items', $message);
            self::assertStringContainsString(MissingPortController::class . '::index()', $message);
            self::assertStringContainsString(CapabilityCheckerInterface::class, $message);
        }
    }
}

/** @internal */
final class MissingPortController
{
    #[Route('/items', name: 'missing_port_items', methods: ['GET'])]
    #[Auth(capabilities: ['items.view'])]
    public function index(): void {}
}
