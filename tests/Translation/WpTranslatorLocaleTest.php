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
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * WP-012, items 33 and 35.
 *
 * @internal
 */
#[CoversClass(WpTranslator::class)]
final class WpTranslatorLocaleTest extends TestCase
{
    use TranslatorStubState;

    #[Test]
    public function switchesAndRestoresAndRefusesUnavailableLocale(): void
    {
        $GLOBALS['__wp_test_translations']['acme']['Hello'] = 'Hello';
        $GLOBALS['__wp_test_locale_catalogues']['pt_BR']['acme']['Hello'] = 'Olá';
        $translator = new WpTranslator(new WpComponentContext('acme', '1.0.0'));

        self::assertSame('Olá', $translator->trans('Hello', [], null, 'pt_BR'));
        self::assertSame('en_US', determine_locale(), 'the locale is restored');
        self::assertSame(['switch:pt_BR', 'restore'], $GLOBALS['__wp_test_locale_switches']);

        // The current locale needs no switch.
        self::assertSame('Hello', $translator->trans('Hello', [], null, 'en_US'));
        self::assertSame(['switch:pt_BR', 'restore'], $GLOBALS['__wp_test_locale_switches']);

        // An uninstalled locale never answers in another one.
        self::assertSame('Hello', $translator->trans('Hello', [], null, 'de_DE'));
        self::assertFalse($translator->has('Hello', null, 'de_DE'));

        // The restore runs when the lookup throws.
        $GLOBALS['__wp_test_locale_catalogues']['fr_FR'] = 'not a catalogue';
        try {
            $translator->has('Hello', null, 'fr_FR');
        } catch (\Throwable) {
            // The stub's lookup fails on a malformed catalogue.
        }
        self::assertSame('en_US', determine_locale());
    }

    #[Test]
    public function getLocaleIsDetermineLocale(): void
    {
        $GLOBALS['__wp_test_locale'] = 'pt_BR';

        self::assertSame('pt_BR', (new WpTranslator(new WpComponentContext('acme', '1.0.0')))->getLocale());
    }
}
