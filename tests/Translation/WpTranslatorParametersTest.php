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
use Stringable;

/**
 * WP-012, item 32: placeholders and plural.
 *
 * @internal
 */
#[CoversClass(WpTranslator::class)]
final class WpTranslatorParametersTest extends TestCase
{
    use TranslatorStubState;

    #[Test]
    public function replacesPlaceholdersAndSelectsPlural(): void
    {
        $translator = new WpTranslator(new WpComponentContext('acme', '1.0.0'));
        $GLOBALS['__wp_test_translations']['acme']['Hello %name%'] = 'Olá %name%';
        $GLOBALS['__wp_test_translations']['acme']['Value {{ value }} is wrong'] = 'Valor {{ value }} errado';
        $GLOBALS['__wp_test_translations']['acme']['%count% file|%count% files'] = ['%count% arquivo', '%count% arquivos'];

        self::assertSame('Olá Ada', $translator->trans('Hello %name%', ['%name%' => 'Ada']));
        self::assertSame('Valor 7 errado', $translator->trans('Value {{ value }} is wrong', ['{{ value }}' => 7]));
        self::assertSame('3 arquivos', $translator->trans('%count% file|%count% files', ['%count%' => 3]));
        self::assertSame('1 arquivo', $translator->trans('%count% file|%count% files', ['%count%' => 1]));
        self::assertSame('Hi x', $translator->trans('Hi %who%', ['%who%' => new class implements Stringable {
            public function __toString(): string
            {
                return 'x';
            }
        }]));
    }
}
