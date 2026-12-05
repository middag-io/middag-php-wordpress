<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Security;

use InvalidArgumentException;
use Middag\WordPress\Security\CapabilityRegistrar;
use Middag\WordPress\Security\Enum\WpCapability;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use WP_Role;

/**
 * @internal
 */
#[CoversClass(CapabilityRegistrar::class)]
final class CapabilityNameFormatTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['__wp_test_roles'] = ['administrator' => new WP_Role('administrator', [])];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__wp_test_roles']);
    }

    #[Test]
    #[DataProvider('badNames')]
    public function registrationRefusesAMalformedNameAndGrantsNothing(string $name): void
    {
        $registrar = new CapabilityRegistrar(['administrator' => ['middag_ok', $name]]);

        try {
            $registrar->register();
            self::fail('The capability name must be refused.');
        } catch (InvalidArgumentException) {
            self::assertFalse($GLOBALS['__wp_test_roles']['administrator']->has_cap('middag_ok'), 'Nothing may be granted.');
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function badNames(): iterable
    {
        yield 'empty' => [''];

        yield 'upper case' => ['Middag_Manage'];

        yield 'leading digit' => ['1manage'];

        yield 'leading underscore' => ['_manage'];

        yield 'space' => ['middag manage'];

        yield 'dash' => ['middag-manage'];

        yield 'quote' => ["middag'manage"];

        yield 'trailing newline' => ["middag_manage\n"];
    }

    #[Test]
    public function wellFormedNamesAreGranted(): void
    {
        $results = (new CapabilityRegistrar(['administrator' => ['middag_manage_2', WpCapability::ManageOptions]]))->register();

        self::assertSame(['administrator:middag_manage_2' => true, 'administrator:manage_options' => true], $results);
    }
}
