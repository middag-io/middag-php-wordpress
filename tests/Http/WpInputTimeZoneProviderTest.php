<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Http;

use DateTimeImmutable;
use DateTimeZone;
use Middag\Framework\Kernel\FrameworkDefaults;
use Middag\Framework\Shared\Contract\InputTimeZoneProviderInterface;
use Middag\Framework\Shared\Date\IsoDateParser;
use Middag\Framework\Shared\Date\UtcInputTimeZoneProvider;
use Middag\WordPress\Http\WpInputTimeZoneProvider;
use Middag\WordPress\Runtime\WpBootstrap;
use Middag\WordPress\Runtime\WpComponentContext;
use Middag\WordPress\Runtime\WpPluginOptions;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * The input time zone of the date rule is the site time zone, `wp_timezone()`
 * (WP-006, row 48). The stubbed `wp_timezone()` follows WordPress: the
 * `timezone_string` option, or `gmt_offset` as a fixed offset.
 *
 * @internal
 */
final class WpInputTimeZoneProviderTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $options = [];

    protected function setUp(): void
    {
        $this->options = $GLOBALS['__wp_test_options'] ?? [];
        unset($GLOBALS['__wp_test_options']['timezone_string'], $GLOBALS['__wp_test_options']['gmt_offset']);
    }

    protected function tearDown(): void
    {
        $GLOBALS['__wp_test_options'] = $this->options;
    }

    #[Test]
    public function itIsTheSiteTimeZone(): void
    {
        $GLOBALS['__wp_test_options']['timezone_string'] = 'America/Sao_Paulo';

        self::assertSame('America/Sao_Paulo', (new WpInputTimeZoneProvider())->inputTimeZone()->getName());
    }

    #[Test]
    public function aDateTimeWithoutAnOffsetIsReadInTheSiteTimeZone(): void
    {
        $GLOBALS['__wp_test_options']['timezone_string'] = 'America/Sao_Paulo';

        $read = (new IsoDateParser(new WpInputTimeZoneProvider()))->parseFormInput('2026-12-11T10:00');

        self::assertInstanceOf(DateTimeImmutable::class, $read);
        self::assertSame('2026-12-11T13:00:00Z', self::utc($read));
    }

    #[Test]
    public function aCalendarDateIsMidnightInTheSiteTimeZone(): void
    {
        $GLOBALS['__wp_test_options']['timezone_string'] = 'America/Sao_Paulo';

        $read = (new IsoDateParser(new WpInputTimeZoneProvider()))->parseFormInput('2026-12-11');

        self::assertInstanceOf(DateTimeImmutable::class, $read);
        self::assertSame('2026-12-11T03:00:00Z', self::utc($read));
    }

    #[Test]
    public function aSiteOnAFixedOffsetReadsInThatOffset(): void
    {
        $GLOBALS['__wp_test_options']['timezone_string'] = '';
        $GLOBALS['__wp_test_options']['gmt_offset'] = '5.5';

        $provider = new WpInputTimeZoneProvider();
        self::assertSame('+05:30', $provider->inputTimeZone()->getName());

        $read = (new IsoDateParser($provider))->parseFormInput('2026-12-11T10:00');
        self::assertInstanceOf(DateTimeImmutable::class, $read);
        self::assertSame('2026-12-11T04:30:00Z', self::utc($read));
    }

    #[Test]
    public function aSiteWithNoSettingIsUtc(): void
    {
        self::assertSame('+00:00', (new WpInputTimeZoneProvider())->inputTimeZone()->getName());
    }

    #[Test]
    public function itIsAskedOnEveryRead(): void
    {
        $provider = new WpInputTimeZoneProvider();

        $GLOBALS['__wp_test_options']['timezone_string'] = 'America/Sao_Paulo';
        self::assertSame('America/Sao_Paulo', $provider->inputTimeZone()->getName());

        $GLOBALS['__wp_test_options']['timezone_string'] = 'Europe/Berlin';
        self::assertSame('Europe/Berlin', $provider->inputTimeZone()->getName());
    }

    #[Test]
    public function theBootstrapReadsInTheSiteZoneAndAPluginMayChooseAnother(): void
    {
        $builder = new ContainerBuilder();
        self::bootstrap()->configure($builder);
        FrameworkDefaults::register($builder);
        self::assertSame(WpInputTimeZoneProvider::class, $builder->findDefinition(InputTimeZoneProviderInterface::class)->getClass());

        // services() of the plugin runs after configure() and before the defaults.
        $builder = new ContainerBuilder();
        self::bootstrap()->configure($builder);
        $builder->register(InputTimeZoneProviderInterface::class, UtcInputTimeZoneProvider::class);
        FrameworkDefaults::register($builder);
        self::assertSame(UtcInputTimeZoneProvider::class, $builder->findDefinition(InputTimeZoneProviderInterface::class)->getClass());
    }

    #[Test]
    public function thePluginBindsItByTheInterfaceIdBeforeOrAfterTheDefaults(): void
    {
        $GLOBALS['__wp_test_options']['timezone_string'] = 'America/Sao_Paulo';

        foreach ([true, false] as $bindFirst) {
            $builder = new ContainerBuilder();

            if ($bindFirst) {
                $builder->register(InputTimeZoneProviderInterface::class, WpInputTimeZoneProvider::class);
            }

            FrameworkDefaults::register($builder);

            if (!$bindFirst) {
                $builder->register(InputTimeZoneProviderInterface::class, WpInputTimeZoneProvider::class);
            }

            self::assertSame(WpInputTimeZoneProvider::class, $builder->findDefinition(InputTimeZoneProviderInterface::class)->getClass());

            $parser = $builder->get(IsoDateParser::class);
            self::assertInstanceOf(IsoDateParser::class, $parser);

            $read = $parser->parseFormInput('2026-12-11T10:00');
            self::assertInstanceOf(DateTimeImmutable::class, $read);
            self::assertSame('2026-12-11T13:00:00Z', self::utc($read));
        }
    }

    private static function utc(DateTimeImmutable $instant): string
    {
        return $instant->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }

    private static function bootstrap(): WpBootstrap
    {
        $pluginFile = '/srv/wp/wp-content/plugins/acme/acme.php';

        return new WpBootstrap(
            new WpComponentContext('acme', '1.0.0', \dirname($pluginFile)),
            new WpPluginOptions(pluginFile: $pluginFile, componentName: 'acme', tablePrefix: 'acme_'),
        );
    }
}
