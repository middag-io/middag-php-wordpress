<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Conformance;

use Middag\Framework\Kernel\Conformance\HostComponentContextConformanceTestCase;
use Middag\Framework\Kernel\Contract\HostComponentContextInterface;
use Middag\WordPress\Runtime\WpComponentContext;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * @internal
 */
#[CoversClass(WpComponentContext::class)]
final class WpComponentContextConformanceTest extends HostComponentContextConformanceTestCase
{
    protected function createContext(): HostComponentContextInterface
    {
        return new WpComponentContext('fixture', '1.0.0', __DIR__);
    }
}
