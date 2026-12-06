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

use Middag\Framework\Kernel\Conformance\BootstrapConformanceTestCase;
use Middag\Framework\Kernel\Contract\BootstrapInterface;
use Middag\WordPress\Runtime\WpBootstrap;
use Middag\WordPress\Runtime\WpComponentContext;
use Middag\WordPress\Runtime\WpProductOptions;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * @internal
 */
#[CoversClass(WpBootstrap::class)]
final class WpBootstrapConformanceTest extends BootstrapConformanceTestCase
{
    protected function createBootstrap(): BootstrapInterface
    {
        $pluginFile = __DIR__ . '/Fixture/acme-fixture.php';

        return new WpBootstrap(
            new WpComponentContext('fixture', '1.0.0', __DIR__ . '/Fixture'),
            new WpProductOptions(pluginFile: $pluginFile, componentName: 'fixture', tablePrefix: 'fixture_'),
        );
    }
}
