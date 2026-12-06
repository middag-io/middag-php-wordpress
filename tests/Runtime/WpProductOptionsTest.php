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

use Closure;
use InvalidArgumentException;
use Middag\WordPress\Runtime\WpProductOptions;
use Middag\WordPress\Security\WpCapabilityMap;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(WpProductOptions::class)]
final class WpProductOptionsTest extends TestCase
{
    private const string PLUGIN_FILE = '/var/www/wp-content/plugins/acme/acme.php';

    /**
     * @param Closure(): WpProductOptions $build
     */
    #[Test]
    #[DataProvider('invalidValues')]
    public function invalidValuesThrow(Closure $build): void
    {
        $this->expectException(InvalidArgumentException::class);

        $build();
    }

    /**
     * @return array<string, array{Closure(): WpProductOptions}>
     */
    public static function invalidValues(): array
    {
        $file = self::PLUGIN_FILE;

        return [
            'empty plugin file' => [static fn (): WpProductOptions => new WpProductOptions('', 'acme', 'acme_')],
            'plugin file that is not PHP' => [static fn (): WpProductOptions => new WpProductOptions('/var/www/acme/readme.txt', 'acme', 'acme_')],
            'empty component' => [static fn (): WpProductOptions => new WpProductOptions($file, '', 'acme_')],
            'component with upper case' => [static fn (): WpProductOptions => new WpProductOptions($file, 'Acme', 'acme_')],
            'component starting with a digit' => [static fn (): WpProductOptions => new WpProductOptions($file, '1acme', 'acme_')],
            'component of 41 characters' => [static fn (): WpProductOptions => new WpProductOptions($file, 'a' . str_repeat('b', 40), 'acme_')],
            'empty table prefix' => [static fn (): WpProductOptions => new WpProductOptions($file, 'acme', '')],
            'table prefix with upper case' => [static fn (): WpProductOptions => new WpProductOptions($file, 'acme', 'Acme_')],
            'table prefix with a dash' => [static fn (): WpProductOptions => new WpProductOptions($file, 'acme', 'acme-')],
            'table prefix with a space' => [static fn (): WpProductOptions => new WpProductOptions($file, 'acme', 'acme ')],
            'table prefix with a trailing newline' => [static fn (): WpProductOptions => new WpProductOptions($file, 'acme', "acme_\n")],
            'negative schema version' => [static fn (): WpProductOptions => new WpProductOptions($file, 'acme', 'acme_', schemaVersion: -1)],
            'cache group with a dash' => [static fn (): WpProductOptions => new WpProductOptions($file, 'acme', 'acme_', cacheGroup: 'acme-cache')],
            'text domain with upper case' => [static fn (): WpProductOptions => new WpProductOptions($file, 'acme', 'acme_', textDomain: 'Acme')],
            'failure table on a prefix starting with a digit' => [static fn (): WpProductOptions => new WpProductOptions($file, 'acme', '1acme_', 1, failureTable: true)],
            'failure table on a prefix of 24 characters' => [static fn (): WpProductOptions => new WpProductOptions($file, 'acme', 'a' . str_repeat('b', 23), 1, failureTable: true)],
            'failure table without a schema' => [static fn (): WpProductOptions => new WpProductOptions($file, 'acme', 'acme_', failureTable: true)],
            'empty vendor directory' => [static fn (): WpProductOptions => new WpProductOptions($file, 'acme', 'acme_', vendorDirectory: '')],
            'empty container directory' => [static fn (): WpProductOptions => new WpProductOptions($file, 'acme', 'acme_', containerDirectory: '')],
        ];
    }

    #[Test]
    public function theDefaultMapDeniesEveryKey(): void
    {
        $options = new WpProductOptions(self::PLUGIN_FILE, 'acme', 'acme_');

        self::assertSame([], $options->capabilities->all());
        self::assertNull($options->capabilities->capabilityFor('orders.view'));
        self::assertNull($options->capabilities->capabilityFor(''));
        self::assertFalse($options->capabilities->isObjectScoped('orders.view'));
    }

    #[Test]
    public function theDerivedValuesFollowTheComponentName(): void
    {
        $options = new WpProductOptions(self::PLUGIN_FILE, 'acme-orders', 'acme_orders_', schemaVersion: 3);

        self::assertSame('acme_orders', $options->cacheGroup);
        self::assertSame('acme-orders', $options->textDomain);
        self::assertSame('acme_orders_schema_version', $options->versionOption());
    }

    #[Test]
    public function theFailureTableDerivesFromTheTablePrefix(): void
    {
        self::assertNull((new WpProductOptions(self::PLUGIN_FILE, 'acme', 'acme_', 1))->failureTable);
        self::assertSame('acme_messenger_failures', (new WpProductOptions(self::PLUGIN_FILE, 'acme', 'acme_', 1, failureTable: true))->failureTable);

        // A prefix named like a WordPress table still gives a table of the product.
        self::assertSame('optionsmessenger_failures', (new WpProductOptions(self::PLUGIN_FILE, 'acme', 'options', 1, failureTable: true))->failureTable);
    }

    #[Test]
    public function aGivenMapIsKept(): void
    {
        $map = new WpCapabilityMap(['orders.view' => 'acme_view_orders'], ['acme_view_orders']);

        $options = new WpProductOptions(self::PLUGIN_FILE, 'acme', 'acme_', capabilities: $map);

        self::assertSame('acme_view_orders', $options->capabilities->capabilityFor('orders.view'));
    }
}
