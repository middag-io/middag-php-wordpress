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

/**
 * The unit test of the translator (WP-012, items 29 to 36): `trans()` and
 * `has()` over the product's text domain.
 *
 * @internal
 */
#[CoversClass(WpTranslator::class)]
final class WpTranslatorTest extends TestCase
{
    use TranslatorStubState;

    #[Test]
    public function transTranslatesAKnownIdThroughTheTextDomain(): void
    {
        $GLOBALS['__wp_test_translations']['acme']['greeting'] = 'Olá';

        self::assertSame('Olá', $this->translator()->trans('greeting'));
    }

    #[Test]
    public function anExplicitTextDomainReplacesTheComponentName(): void
    {
        $GLOBALS['__wp_test_translations']['acme-text']['greeting'] = 'Oi';
        $GLOBALS['__wp_test_translations']['acme']['greeting'] = 'Olá';

        self::assertSame('Oi', (new WpTranslator(new WpComponentContext('acme', '1.0.0'), 'acme-text'))->trans('greeting'));
    }

    #[Test]
    public function anUnknownIdRoundTripsFormatted(): void
    {
        self::assertSame('plain message', $this->translator()->trans('plain message'));
        self::assertSame('Hi Ada', $this->translator()->trans('Hi %name%', ['%name%' => 'Ada']));
    }

    #[Test]
    public function hasAnswersFromTheCatalogue(): void
    {
        $GLOBALS['__wp_test_translations']['acme']['greeting'] = 'Olá';

        self::assertTrue($this->translator()->has('greeting'));
        self::assertFalse($this->translator()->has('missing'));
        self::assertFalse($this->translator()->has('greeting', 'another-plugin'));
    }

    #[Test]
    public function knownPluralIdsGoThroughNGettext(): void
    {
        $GLOBALS['__wp_test_translations']['acme']['%count% item|%count% items'] = ['%count% item', '%count% itens'];

        self::assertSame('1 item', $this->translator()->trans('%count% item|%count% items', ['%count%' => 1]));
        self::assertSame('2 itens', $this->translator()->trans('%count% item|%count% items', ['%count%' => 2]));
    }

    private function translator(): WpTranslator
    {
        return new WpTranslator(new WpComponentContext('acme', '1.0.0'));
    }
}
