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
 * WP-012, item 31.
 *
 * @internal
 */
#[CoversClass(WpTranslator::class)]
final class WpTranslatorProbeTest extends TestCase
{
    use TranslatorStubState;

    #[Test]
    public function probesTheCatalogueNotTheEcho(): void
    {
        // An entry whose translation equals its source counts.
        $GLOBALS['__wp_test_translations']['acme']['Save'] = 'Save';
        $GLOBALS['__wp_test_translations']['acme']['one file|%count% files'] = ['one file', '%count% files'];
        $translator = new WpTranslator(new WpComponentContext('acme', '1.0.0'));

        self::assertTrue($translator->has('Save'));
        self::assertFalse($translator->has('Missing'));
        self::assertTrue($translator->has('one file|%count% files'), 'a pipe id is looked up by its singular');
    }
}
