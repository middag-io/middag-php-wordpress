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

use Middag\Framework\Translation\MissingTexts;
use Middag\WordPress\Runtime\WpComponentContext;
use Middag\WordPress\Tests\Bus\Fixture\RecordingLogger;
use Middag\WordPress\Translation\WpTranslator;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * WP-012 rule 32: unknown ids are formatted without WordPress, known ids go
 * through gettext.
 *
 * @internal
 */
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

    #[Test]
    public function aKeyThatNoLanguageHasIsToldOnceForEachLanguage(): void
    {
        $logger = new RecordingLogger();
        $translator = new WpTranslator(new WpComponentContext('acme', '1.0.0'), missing: new MissingTexts($logger));
        $GLOBALS['__wp_test_translations']['acme'] = ['greeting' => 'Olá'];

        self::assertSame('order_saved', $translator->trans('order_saved'));
        $translator->trans('order_saved');
        self::assertCount(1, $logger->records);

        // The domain of another plugin is never read, so its key shows too.
        $translator->trans('order_saved', [], 'another-plugin');
        self::assertCount(2, $logger->records);

        // A text that exists, a sentence, and a text that only the current language has.
        $translator->trans('greeting');
        $translator->trans('This value should not be blank.', [], 'validators');
        $translator->trans('greeting', [], null, 'xx_XX');
        self::assertCount(2, $logger->records);

        // Before `init` nobody knows which texts there are.
        $GLOBALS['__wp_test_did_action']['init'] = 0;
        $translator->trans('order_sent');
        self::assertCount(2, $logger->records);
    }
}
