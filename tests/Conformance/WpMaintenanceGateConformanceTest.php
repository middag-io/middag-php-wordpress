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

use Middag\Framework\Kernel\Conformance\MaintenanceGateConformanceTestCase;
use Middag\Framework\Kernel\Contract\MaintenanceGateInterface;
use Middag\WordPress\Runtime\WpMaintenanceGate;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * enterMaintenance() writes the drop-in file core writes while it upgrades;
 * leaveMaintenance() deletes it.
 *
 * @internal
 */
#[CoversClass(WpMaintenanceGate::class)]
final class WpMaintenanceGateConformanceTest extends MaintenanceGateConformanceTestCase
{
    protected function setUp(): void
    {
        if (!is_dir(ABSPATH)) {
            mkdir(ABSPATH, 0o777, true);
        }
    }

    protected function tearDown(): void
    {
        $this->leaveMaintenance();
    }

    protected function createGate(): MaintenanceGateInterface
    {
        return new WpMaintenanceGate();
    }

    protected function enterMaintenance(): void
    {
        file_put_contents(ABSPATH . '.maintenance', '<?php $upgrading = ' . time() . ';');
    }

    protected function leaveMaintenance(): void
    {
        if (is_file(ABSPATH . '.maintenance')) {
            unlink(ABSPATH . '.maintenance');
        }
    }
}
