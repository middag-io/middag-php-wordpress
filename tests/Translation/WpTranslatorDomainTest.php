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
 * WP-012, item 30.
 *
 * @internal
 */
#[CoversClass(WpTranslator::class)]
final class WpTranslatorDomainTest extends TestCase
{
    use TranslatorStubState;

    #[Test]
    public function mapsDomainsAndDoesNotReadForeignOnes(): void
    {
        $GLOBALS['__wp_test_translations']['acme']['greeting'] = 'Olá';
        $GLOBALS['__wp_test_translations']['acme-lib']['greeting'] = 'Oi';
        $GLOBALS['__wp_test_translations']['other-plugin']['greeting'] = 'Alheio';
        $translator = new WpTranslator(new WpComponentContext('acme', '1.0.0'), null, ['acme-lib']);

        foreach ([null, 'messages', 'validators', 'acme'] as $domain) {
            self::assertSame('Olá', $translator->trans('greeting', [], $domain), (string) $domain);
            self::assertTrue($translator->has('greeting', $domain), (string) $domain);
        }

        self::assertSame('Oi', $translator->trans('greeting', [], 'acme-lib'));

        $reads = $GLOBALS['__wp_test_catalogue_reads'];
        self::assertSame('greeting', $translator->trans('greeting', [], 'other-plugin'));
        self::assertFalse($translator->has('greeting', 'other-plugin'));
        self::assertSame($reads, $GLOBALS['__wp_test_catalogue_reads'], 'an unlisted domain is never read');
    }
}
