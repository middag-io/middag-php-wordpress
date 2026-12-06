<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Translation;

use Middag\WordPress\Runtime\WpComponentContext;
use Middag\WordPress\Translation\WpTranslator;
use MO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Translation_Entry;
use WP_Translations;

/**
 * The translator against a text domain loaded by WordPress itself.
 *
 * @internal
 */
#[CoversClass(WpTranslator::class)]
final class WpTranslatorIntegrationTest extends TestCase
{
    public const string DOMAIN = 'middaglib-it';

    protected function setUp(): void
    {
        parent::setUp();
        self::loadTextDomain();
    }

    protected function tearDown(): void
    {
        unload_textdomain(self::DOMAIN);
        parent::tearDown();
    }

    public static function loadTextDomain(): void
    {
        // The .mo path is the WordPress convention; WordPress picks the
        // .l10n.php file next to it.
        self::assertTrue(load_textdomain(self::DOMAIN, __DIR__ . '/../Fixtures/languages/' . self::DOMAIN . '.mo'));
    }

    #[Test]
    public function translatesThroughTheLoadedTextDomain(): void
    {
        self::assertTrue(is_textdomain_loaded(self::DOMAIN));
        self::assertInstanceOf(WP_Translations::class, get_translations_for_domain(self::DOMAIN));

        $translator = self::translator();

        self::assertSame('Olá Ada', $translator->trans('Hello %name%', ['%name%' => 'Ada']));
        self::assertSame('Untranslated', $translator->trans('Untranslated'));
        self::assertTrue($translator->has('Hello %name%'));
        self::assertFalse($translator->has('Untranslated'));
    }

    #[Test]
    public function pluralFormsFollowTheDomainRules(): void
    {
        $translator = self::translator();
        $key = '%count% item|%count% items';

        self::assertTrue($translator->has($key), 'the l10n file keys the entry as "singular\0plural"');
        self::assertSame('1 item', $translator->trans($key, ['%count%' => 1]));
        self::assertSame('5 itens', $translator->trans($key, ['%count%' => 5]));
    }

    /**
     * A loader on override_load_textdomain can still put a legacy MO object
     * in the catalogue; the probe asks it with translate() and compares the
     * answer with the source.
     */
    #[Test]
    public function aLegacyMoCatalogueIsProbedToo(): void
    {
        unload_textdomain(self::DOMAIN);

        $mo = new MO();
        $mo->add_entry(new Translation_Entry(['singular' => 'Hello %name%', 'translations' => ['Olá %name%']]));
        $GLOBALS['l10n'][self::DOMAIN] = $mo;

        $translator = self::translator();

        self::assertInstanceOf(MO::class, get_translations_for_domain(self::DOMAIN));
        self::assertTrue($translator->has('Hello %name%'));
        self::assertFalse($translator->has('Untranslated'));
        self::assertSame('Olá Ada', $translator->trans('Hello %name%', ['%name%' => 'Ada']));
    }

    #[Test]
    public function anUnloadedDomainReturnsTheKey(): void
    {
        unload_textdomain(self::DOMAIN);

        self::assertSame('Hello Ada', self::translator()->trans('Hello %name%', ['%name%' => 'Ada']));
    }

    public static function translator(): WpTranslator
    {
        return new WpTranslator(new WpComponentContext(self::DOMAIN, '1.0.0'));
    }
}
