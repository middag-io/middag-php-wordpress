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
 * WP-012, item 32: unknown ids are formatted without WordPress, known ids go
 * through gettext.
 *
 * @internal
 */
#[CoversClass(WpTranslator::class)]
final class WpTranslatorTransTest extends TestCase
{
    use TranslatorStubState;

    #[Test]
    public function formatsUnknownIdsAndTranslatesKnownOnes(): void
    {
        $translator = new WpTranslator(new WpComponentContext('acme', '1.0.0'));
        // A gettext filter that would mark every string WordPress translates.
        $GLOBALS['__wp_test_translations']['acme'] = [];

        self::assertSame('This value is not valid.', $translator->trans('This value is not valid.', [], 'validators'));
        self::assertSame('one apple', $translator->trans('one apple|%count% apples', ['%count%' => 1]));

        $GLOBALS['__wp_test_translations']['acme']['Hello'] = 'Olá';
        self::assertSame('Olá', $translator->trans('Hello'));
    }
}
