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

use Middag\Framework\Translation\Conformance\TranslatorConformanceTestCase;
use Middag\WordPress\Runtime\WpComponentContext;
use Middag\WordPress\Translation\WpTranslator;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * WP-012, item 37: the framework's translator kit.
 *
 * @internal
 */
#[CoversClass(WpTranslator::class)]
final class WpTranslatorConformanceTest extends TranslatorConformanceTestCase
{
    use TranslatorStubState;

    protected function createTranslator(): TranslatorInterface
    {
        $GLOBALS['__wp_test_translations']['acme']['fw023.greeting'] = 'Hello there';
        $GLOBALS['__wp_test_locale_catalogues']['pt_BR']['acme']['fw023.greeting'] = 'Olá';

        return new WpTranslator(new WpComponentContext('acme', '1.0.0'));
    }

    protected function knownId(): array
    {
        return ['id' => 'fw023.greeting', 'domain' => 'messages', 'text' => 'Hello there'];
    }

    protected function otherLocale(): ?array
    {
        return ['locale' => 'pt_BR', 'text' => 'Olá'];
    }
}
