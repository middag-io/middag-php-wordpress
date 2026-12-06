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

/**
 * Resets the gettext and locale stubs around each test: `init` has fired,
 * the locale is en_US and no catalogue is loaded.
 */
trait TranslatorStubState
{
    protected function setUp(): void
    {
        $GLOBALS['__wp_test_translations'] = [];
        $GLOBALS['__wp_test_locale_catalogues'] = [];
        $GLOBALS['__wp_test_locale_stack'] = [];
        $GLOBALS['__wp_test_locale_switches'] = [];
        $GLOBALS['__wp_test_catalogue_reads'] = 0;
        $GLOBALS['__wp_test_translations_format'] = 'l10n';
        $GLOBALS['__wp_test_locale'] = 'en_US';
        $GLOBALS['__wp_test_did_action']['init'] = 1;
    }

    protected function tearDown(): void
    {
        unset(
            $GLOBALS['__wp_test_translations'],
            $GLOBALS['__wp_test_locale_catalogues'],
            $GLOBALS['__wp_test_locale_stack'],
            $GLOBALS['__wp_test_locale_switches'],
            $GLOBALS['__wp_test_catalogue_reads'],
            $GLOBALS['__wp_test_translations_format'],
            $GLOBALS['__wp_test_locale'],
            $GLOBALS['__wp_test_did_action']['init'],
            $GLOBALS['__middag_test_wp_filters'],
        );
    }
}
