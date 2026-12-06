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
 * WP-012, item 34.
 *
 * @internal
 */
#[CoversClass(WpTranslator::class)]
final class WpTranslatorTimingTest extends TestCase
{
    use TranslatorStubState;

    #[Test]
    public function doesNotTouchCataloguesBeforeInit(): void
    {
        $GLOBALS['__wp_test_did_action']['init'] = 0;
        $GLOBALS['__wp_test_translations']['acme']['Hello %name%'] = 'Olá %name%';
        $translator = new WpTranslator(new WpComponentContext('acme', '1.0.0'));

        self::assertFalse($translator->has('Hello %name%'));
        self::assertSame('Hello Ada', $translator->trans('Hello %name%', ['%name%' => 'Ada']));
        self::assertSame(0, $GLOBALS['__wp_test_catalogue_reads']);
    }
}
