<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Runtime\Composition;

use Middag\Framework\Http\Inertia\InertiaConfiguration;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Tests\Runtime\Fixture\InertiaOverrideKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * WP-011: the product configures Inertia the Symfony way, by overriding the
 * InertiaConfiguration definition in services(); its definition wins over the
 * bootstrap default.
 *
 * @internal
 */
#[CoversClass(WpKernel::class)]
final class InertiaConfigurationOverrideTest extends TestCase
{
    protected function setUp(): void
    {
        WpKernel::resetAll();
    }

    protected function tearDown(): void
    {
        WpKernel::resetAll();
    }

    #[Test]
    public function aServicesOverrideOfTheInertiaConfigurationWinsOverTheBootstrapDefault(): void
    {
        InertiaOverrideKernel::init();

        $configuration = InertiaOverrideKernel::get(InertiaConfiguration::class);

        self::assertInstanceOf(InertiaConfiguration::class, $configuration);
        self::assertSame('product-app', $configuration->appId);
        self::assertSame('product-1', $configuration->version);
    }
}
