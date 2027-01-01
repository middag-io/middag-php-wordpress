<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Tooling;

use Middag\Framework\Form\Conformance\EntitySourceConformanceTestCase;
use Middag\Framework\Form\Contract\EntitySourceInterface;
use Middag\Framework\Kernel\Conformance\FailedModuleRegistryConformanceTestCase;
use Middag\Framework\Kernel\Conformance\LoaderFailurePolicyConformanceTestCase;
use Middag\Framework\Kernel\Conformance\ServiceLoaderConformanceTestCase;
use Middag\Framework\Kernel\Contract\FailedModuleRegistryInterface;
use Middag\Framework\Kernel\Contract\LoaderFailurePolicyInterface;
use Middag\Framework\Kernel\Contract\ServiceLoaderInterface;
use Middag\Framework\Privacy\Conformance\PersonalDataPlaceConformanceTestCase;
use Middag\Framework\Privacy\Contract\PersonalDataPlaceInterface;
use Middag\WordPress\Tests\Architecture\ConformanceKit;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * WP-006 rule 4: every kit piece of FW-024 has a `final` subclass of this
 * package under `tests/`, found by the kit class it extends, wherever it
 * lives. "Kit answers" of WP-006 gives some pieces more than one subclass
 * (one per cache backend, the access kit on the stubs and on a real
 * WordPress, the session kit logged in and anonymous), so the test asks for
 * at least one and requires every concrete one to be `final`.
 *
 * @internal
 */
#[CoversNothing] // Runs no line of src/: it reads source, reflection or documents.
final class KitCoverageTest extends TestCase
{
    /**
     * Kit pieces of contracts that are not host ports: the framework's
     * `API-STABILITY.md` (section "Ports") classes their contract "-", WP-006
     * rule 1 lists only the contracts FW-024 puts in a class, and the
     * framework names other fulfilers (the proprietary core, the Moodle
     * adapter, the standalone demo). The test checks below that each one
     * still is classed "-" and has no row in the WP-006 table.
     *
     * @var array<string, string> kit piece => the contract it proves
     */
    private const array NOT_A_HOST_PORT = [
        FailedModuleRegistryConformanceTestCase::class => FailedModuleRegistryInterface::class,
        LoaderFailurePolicyConformanceTestCase::class => LoaderFailurePolicyInterface::class,
        EntitySourceConformanceTestCase::class => EntitySourceInterface::class,
        PersonalDataPlaceConformanceTestCase::class => PersonalDataPlaceInterface::class,
    ];

    /**
     * Kit pieces of host ports WP-006 refuses: `ServiceDiscovery` is the one
     * discovery (row 46), and `NoSecondDiscoveryTest` fails on a class that
     * implements the contract, so no WordPress subclass of the kit can exist.
     * The test checks below that WP-006 still refuses each one.
     *
     * @var array<string, string> kit piece => the contract it proves
     */
    private const array REFUSED_PORT = [
        ServiceLoaderConformanceTestCase::class => ServiceLoaderInterface::class,
    ];

    #[Test]
    public function everyKitPieceHasAFinalWordPressSubclass(): void
    {
        $pieces = ConformanceKit::pieces();
        self::assertGreaterThan(15, \count($pieces), 'too few kit pieces found in the framework: the scan is broken');

        $this->assertTheExemptionsStillHold();

        $subclasses = ConformanceKit::subclasses($pieces);
        self::assertGreaterThan(15, \count($subclasses), 'too few kit subclasses found under tests/: the scan is broken');

        $missing = [];
        $notFinal = [];

        foreach ($pieces as $piece) {
            if (isset(self::NOT_A_HOST_PORT[$piece]) || isset(self::REFUSED_PORT[$piece])) {
                continue;
            }

            $found = 0;
            foreach ($subclasses as $subclass) {
                if ($subclass->isAbstract() || !$subclass->isSubclassOf($piece)) {
                    continue;
                }

                ++$found;
                if (!$subclass->isFinal()) {
                    $notFinal[] = $subclass->getName() . ' extends ' . $piece;
                }
            }

            if (0 === $found) {
                $missing[] = $piece;
            }
        }

        self::assertSame([], $missing, 'kit pieces with no WordPress subclass under tests/ (WP-006 rule 4)');
        self::assertSame([], array_values(array_unique($notFinal)), 'kit subclasses that are not final (WP-006 rule 4)');
    }

    private function assertTheExemptionsStillHold(): void
    {
        $classes = PortTable::frameworkClasses();
        $named = [];
        foreach (PortTable::recordRows() as $row) {
            foreach (PortTable::shortNames($row['cells'][1] ?? '') as $name) {
                $named[$name] = true;
            }
        }

        foreach (self::NOT_A_HOST_PORT as $piece => $contract) {
            $parts = explode('\\', $contract);
            self::assertTrue(class_exists($piece), $piece . ' is gone: drop it from the exemptions');
            self::assertSame('-', $classes[$contract] ?? null, $contract . ' is no longer "not a host port" in the framework: its kit piece needs a subclass');
            self::assertArrayNotHasKey(end($parts), $named, $contract . ' has a row in WP-006: its kit piece needs a subclass');
        }

        $answers = [];
        foreach (PortTable::recordRows() as $row) {
            foreach (PortTable::shortNames($row['cells'][1] ?? '') as $name) {
                $answers[$name] = $row['cells'][2] ?? '';
            }
        }

        foreach (self::REFUSED_PORT as $piece => $contract) {
            $parts = explode('\\', $contract);
            self::assertTrue(class_exists($piece), $piece . ' is gone: drop it from the exemptions');
            self::assertStringStartsWith('refused', $answers[end($parts)] ?? '', $contract . ' is no longer refused in WP-006: its kit piece needs a subclass');
        }
    }
}
