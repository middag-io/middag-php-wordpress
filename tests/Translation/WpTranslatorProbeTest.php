<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Translation;

use Middag\WordPress\Runtime\WpComponentContext;
use Middag\WordPress\Translation\WpTranslator;
use NOOP_Translations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Translations;
use WP_Translations;

/**
 * WP-012, item 31.
 *
 * @internal
 */
#[CoversClass(WpTranslator::class)]
final class WpTranslatorProbeTest extends TestCase
{
    use TranslatorStubState;

    #[Test]
    public function probesAWordPressL10nCatalogueThroughItsController(): void
    {
        // An entry whose translation equals its source counts: the controller
        // answers false only for a string it does not hold.
        $GLOBALS['__wp_test_translations']['acme']['Save'] = 'Save';
        $GLOBALS['__wp_test_translations']['acme']['one file|%count% files'] = ['um arquivo', '%count% arquivos'];
        $translator = self::translator();

        self::assertInstanceOf(WP_Translations::class, get_translations_for_domain('acme'));
        self::assertTrue($translator->has('Save'));
        self::assertFalse($translator->has('Missing'));
        self::assertTrue($translator->has('one file|%count% files'), 'a pipe id is looked up as a plural entry');
        self::assertFalse($translator->has('one file'), 'the singular alone is not a key of an l10n plural entry');
        self::assertSame('5 arquivos', $translator->trans('one file|%count% files', ['%count%' => 5]));
    }

    #[Test]
    public function aPipeIdFindsAnL10nEntryStoredUnderItsSingularOnly(): void
    {
        $GLOBALS['__wp_test_translations']['acme']['one file'] = 'um arquivo';

        self::assertTrue(self::translator()->has('one file|%count% files'));
    }

    #[Test]
    public function probesALegacyMoCatalogueByComparingWithTheSource(): void
    {
        $GLOBALS['__wp_test_translations_format'] = 'mo';
        $GLOBALS['__wp_test_translations']['acme']['Save'] = 'Salvar';
        $GLOBALS['__wp_test_translations']['acme']['Same'] = 'Same';
        $GLOBALS['__wp_test_translations']['acme']['one file|%count% files'] = ['um arquivo', '%count% arquivos'];
        $translator = self::translator();

        self::assertInstanceOf(Translations::class, get_translations_for_domain('acme'));
        self::assertTrue($translator->has('Save'));
        self::assertFalse($translator->has('Missing'));
        self::assertFalse($translator->has('Same'), 'translate() cannot tell an identical translation from a miss');
        self::assertTrue($translator->has('one file|%count% files'));
        self::assertSame('Salvar', $translator->trans('Save'));
    }

    #[Test]
    public function anUnloadedDomainHoldsNothing(): void
    {
        $GLOBALS['__wp_test_translations_format'] = 'noop';
        $translator = self::translator();

        self::assertInstanceOf(NOOP_Translations::class, get_translations_for_domain('acme'));
        self::assertFalse($translator->has('Save'));
        self::assertFalse($translator->has('one file|%count% files'));
        self::assertSame('Save', $translator->trans('Save'));
    }

    /**
     * The stub carries the public surface of each WordPress catalogue object,
     * so a call the host lacks fails here as it would on WordPress.
     */
    #[Test]
    public function theStubCataloguesHaveTheWordPressSurface(): void
    {
        $l10n = get_translations_for_domain('acme');

        self::assertInstanceOf(WP_Translations::class, $l10n);
        self::assertFalse(method_exists($l10n, 'translate_entry'));

        foreach (['translate', 'translate_plural', 'make_entry', '__get'] as $method) {
            self::assertTrue(method_exists($l10n, $method), $method);
        }

        foreach ([Translations::class, NOOP_Translations::class] as $legacy) {
            foreach (['translate', 'translate_plural', 'translate_entry'] as $method) {
                self::assertTrue(method_exists($legacy, $method), $legacy . '::' . $method);
            }
        }
    }

    private static function translator(): WpTranslator
    {
        return new WpTranslator(new WpComponentContext('acme', '1.0.0'));
    }
}
