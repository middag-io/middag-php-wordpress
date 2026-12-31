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
use Middag\WordPress\Runtime\WpPluginOptions;
use Middag\WordPress\Runtime\WpPrivateDirectory;
use Middag\WordPress\Security\WpCapabilityMap;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
final class WpPluginOptionsTest extends TestCase
{
    private const string PLUGIN_FILE = '/var/www/wp-content/plugins/acme/acme.php';

    /**
     * @param Closure(): WpPluginOptions $build
     */
    #[Test]
    #[DataProvider('invalidValues')]
    public function invalidValuesThrow(Closure $build): void
    {
        $this->expectException(InvalidArgumentException::class);

        $build();
    }

    /**
     * @return array<string, array{Closure(): WpPluginOptions}>
     */
    public static function invalidValues(): array
    {
        $file = self::PLUGIN_FILE;

        return [
            'empty plugin file' => [static fn (): WpPluginOptions => new WpPluginOptions('', 'acme', 'acme_')],
            'plugin file that is not PHP' => [static fn (): WpPluginOptions => new WpPluginOptions('/var/www/acme/readme.txt', 'acme', 'acme_')],
            'empty component' => [static fn (): WpPluginOptions => new WpPluginOptions($file, '', 'acme_')],
            'component with upper case' => [static fn (): WpPluginOptions => new WpPluginOptions($file, 'Acme', 'acme_')],
            'component starting with a digit' => [static fn (): WpPluginOptions => new WpPluginOptions($file, '1acme', 'acme_')],
            'component of 41 characters' => [static fn (): WpPluginOptions => new WpPluginOptions($file, 'a' . str_repeat('b', 40), 'acme_')],
            'empty table prefix' => [static fn (): WpPluginOptions => new WpPluginOptions($file, 'acme', '')],
            'table prefix with upper case' => [static fn (): WpPluginOptions => new WpPluginOptions($file, 'acme', 'Acme_')],
            'table prefix with a dash' => [static fn (): WpPluginOptions => new WpPluginOptions($file, 'acme', 'acme-')],
            'table prefix with a space' => [static fn (): WpPluginOptions => new WpPluginOptions($file, 'acme', 'acme ')],
            'table prefix with a trailing newline' => [static fn (): WpPluginOptions => new WpPluginOptions($file, 'acme', "acme_\n")],
            'negative schema version' => [static fn (): WpPluginOptions => new WpPluginOptions($file, 'acme', 'acme_', schemaVersion: -1)],
            'cache group with a dash' => [static fn (): WpPluginOptions => new WpPluginOptions($file, 'acme', 'acme_', cacheGroup: 'acme-cache')],
            'cache group of 41 characters' => [static fn (): WpPluginOptions => new WpPluginOptions($file, 'acme', 'acme_', cacheGroup: str_repeat('g', 41))],
            'text domain with upper case' => [static fn (): WpPluginOptions => new WpPluginOptions($file, 'acme', 'acme_', textDomain: 'Acme')],
            'failure table on a prefix starting with a digit' => [static fn (): WpPluginOptions => new WpPluginOptions($file, 'acme', '1acme_', 1, failureTable: true)],
            'failure table on a prefix of 24 characters' => [static fn (): WpPluginOptions => new WpPluginOptions($file, 'acme', 'a' . str_repeat('b', 23), 1, failureTable: true)],
            'failure table without a schema' => [static fn (): WpPluginOptions => new WpPluginOptions($file, 'acme', 'acme_', failureTable: true)],
            'empty vendor directory' => [static fn (): WpPluginOptions => new WpPluginOptions($file, 'acme', 'acme_', vendorDirectory: '')],
            'empty container directory' => [static fn (): WpPluginOptions => new WpPluginOptions($file, 'acme', 'acme_', containerDirectory: '')],
            'no redelivery before the failure table' => [static fn (): WpPluginOptions => new WpPluginOptions($file, 'acme', 'acme_', maxRedeliveries: 0)],
            'a time zone that is not a name' => [static fn (): WpPluginOptions => new WpPluginOptions($file, 'acme', 'acme_', scheduleTimezone: 'Brasilia')],
            'a redelivery cap above 50' => [static fn (): WpPluginOptions => new WpPluginOptions($file, 'acme', 'acme_', maxRedeliveries: 51)],
        ];
    }

    #[Test]
    public function theDefaultMapDeniesEveryKey(): void
    {
        $options = new WpPluginOptions(self::PLUGIN_FILE, 'acme', 'acme_');

        self::assertSame([], $options->capabilities->all());
        self::assertNull($options->capabilities->capabilityFor('orders.view'));
        self::assertNull($options->capabilities->capabilityFor(''));
        self::assertFalse($options->capabilities->isObjectScoped('orders.view'));
    }

    #[Test]
    public function theDerivedValuesFollowTheComponentName(): void
    {
        $options = new WpPluginOptions(self::PLUGIN_FILE, 'acme-orders', 'acme_orders_', schemaVersion: 3);

        self::assertSame('acme_orders', $options->cacheGroup);
        // The longest group the cache pool takes, as the options take it.
        self::assertSame(str_repeat('g', 40), (new WpPluginOptions(self::PLUGIN_FILE, 'acme', 'acme_', cacheGroup: str_repeat('g', 40)))->cacheGroup);
        self::assertSame('acme-orders', $options->textDomain);
        self::assertSame('acme_orders_schema_version', $options->versionOption());
    }

    #[Test]
    #[DataProvider('pluginFiles')]
    public function theSlugIsTheDirectoryOfThePluginFile(string $pluginFile, string $slug): void
    {
        self::assertSame($slug, (new WpPluginOptions($pluginFile, 'acme', 'acme_'))->pluginSlug());
        self::assertSame($slug, WpPrivateDirectory::pluginSlug($pluginFile), 'the library names its folders with the same slug');
    }

    /** @return iterable<string, array{string, string}> */
    public static function pluginFiles(): iterable
    {
        yield 'a name already in the form' => ['/srv/wp-content/plugins/acme-orders/acme-orders.php', 'acme-orders'];

        yield 'the file has another name' => ['/srv/wp-content/plugins/acme_orders/main.php', 'acme_orders'];

        yield 'upper case' => ['/srv/wp-content/plugins/Acme-Orders/plugin.php', 'acme-orders'];

        yield 'a run of other characters' => ['/srv/wp-content/plugins/acme  orders.v2/plugin.php', 'acme-orders-v2'];

        yield 'other characters at the beginning' => ['/srv/wp-content/plugins/__(acme)/plugin.php', 'acme-'];

        yield 'nothing is left' => ['/srv/wp-content/plugins/---/plugin.php', 'plugin'];

        yield 'a file with no directory' => ['plugin.php', 'plugin'];
    }

    #[Test]
    public function theFailureTableDerivesFromTheTablePrefix(): void
    {
        self::assertNull((new WpPluginOptions(self::PLUGIN_FILE, 'acme', 'acme_', 1))->failureTable);
        self::assertSame('acme_messenger_failures', (new WpPluginOptions(self::PLUGIN_FILE, 'acme', 'acme_', 1, failureTable: true))->failureTable);

        // A prefix named like a WordPress table still gives a table of the plugin.
        self::assertSame('optionsmessenger_failures', (new WpPluginOptions(self::PLUGIN_FILE, 'acme', 'options', 1, failureTable: true))->failureTable);
    }

    #[Test]
    public function aGivenMapIsKept(): void
    {
        $map = new WpCapabilityMap(['orders.view' => 'acme_view_orders'], ['acme_view_orders']);

        $options = new WpPluginOptions(self::PLUGIN_FILE, 'acme', 'acme_', capabilities: $map);

        self::assertSame('acme_view_orders', $options->capabilities->capabilityFor('orders.view'));
    }
}
