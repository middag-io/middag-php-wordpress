<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      Michael Meneses <michael@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Support;

use Middag\Framework\Shared\Attribute\TrustedOutput;
use Middag\WordPress\Support\ShortcodeSupport;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(ShortcodeSupport::class)]
final class ShortcodeSupportTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['__wp_test_shortcodes'] = [];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__wp_test_shortcodes']);
    }

    #[Test]
    public function addDelegatesToWordPress(): void
    {
        ShortcodeSupport::add('middag_box', static fn (): string => 'rendered');

        self::assertArrayHasKey('middag_box', $GLOBALS['__wp_test_shortcodes']);
        self::assertSame('rendered', $GLOBALS['__wp_test_shortcodes']['middag_box']());
    }

    #[Test]
    public function theHandlerReceivesTheShortcodeArguments(): void
    {
        ShortcodeSupport::add('middag_box', static fn (array|string $atts, ?string $content, string $tag): string => sprintf('<p>%s|%s|%s</p>', $atts['id'] ?? '', $content, $tag));

        self::assertSame('<p>7|body|middag_box</p>', $GLOBALS['__wp_test_shortcodes']['middag_box'](['id' => '7'], 'body', 'middag_box'));
    }

    /**
     * The output of a handler is filtered with wp_kses_post() before
     * WordPress injects it into the page.
     */
    #[Test]
    public function aHandlerOutputIsSanitizedWithKsesPost(): void
    {
        ShortcodeSupport::add('middag_box', static fn (): string => '<p>ok</p><script>alert(1)</script>');

        $output = $GLOBALS['__wp_test_shortcodes']['middag_box']();

        self::assertStringNotContainsString('<script>', $output);
        self::assertSame('<p>ok</p>alert(1)', $output);
    }

    /**
     * A handler marked with #[TrustedOutput] answers for its own escaping, and
     * its output reaches WordPress unchanged.
     */
    #[Test]
    #[DataProvider('trustedHandlers')]
    public function aHandlerMarkedTrustedOutputIsNotSanitized(callable $handler): void
    {
        ShortcodeSupport::add('middag_box', $handler);

        self::assertSame('<p>ok</p><script>alert(1)</script>', $GLOBALS['__wp_test_shortcodes']['middag_box']());
    }

    /**
     * @return iterable<string, array{0: callable}>
     */
    public static function trustedHandlers(): iterable
    {
        yield 'a closure' => [#[TrustedOutput] static fn (): string => '<p>ok</p><script>alert(1)</script>'];

        yield 'an invokable class' => [new TrustedInvokableShortcode()];

        yield 'an invokable whose __invoke is marked' => [new TrustedInvokeMethodShortcode()];

        yield 'an object method' => [[new TrustedMethodShortcode(), 'render']];

        yield 'a static method' => [TrustedMethodShortcode::class . '::renderStatic'];
    }

    #[Test]
    public function aMethodHandlerWithoutTheAttributeIsSanitized(): void
    {
        ShortcodeSupport::add('middag_box', [new TrustedMethodShortcode(), 'untrusted']);

        self::assertSame('<p>ok</p>alert(1)', $GLOBALS['__wp_test_shortcodes']['middag_box']());
    }

    #[Test]
    public function removeDelegatesToWordPress(): void
    {
        ShortcodeSupport::add('middag_box', static fn (): string => 'rendered');
        self::assertArrayHasKey('middag_box', $GLOBALS['__wp_test_shortcodes']);

        ShortcodeSupport::remove('middag_box');

        self::assertArrayNotHasKey('middag_box', $GLOBALS['__wp_test_shortcodes']);
    }

    #[Test]
    public function renderDelegatesToDoShortcode(): void
    {
        self::assertSame('[middag_box]hello[/middag_box]', ShortcodeSupport::render('[middag_box]hello[/middag_box]'));
    }
}

/** @internal */
#[TrustedOutput]
final class TrustedInvokableShortcode
{
    public function __invoke(): string
    {
        return '<p>ok</p><script>alert(1)</script>';
    }
}

/** @internal */
final class TrustedInvokeMethodShortcode
{
    #[TrustedOutput]
    public function __invoke(): string
    {
        return '<p>ok</p><script>alert(1)</script>';
    }
}

/** @internal */
final class TrustedMethodShortcode
{
    #[TrustedOutput]
    public function render(): string
    {
        return '<p>ok</p><script>alert(1)</script>';
    }

    #[TrustedOutput]
    public static function renderStatic(): string
    {
        return '<p>ok</p><script>alert(1)</script>';
    }

    public function untrusted(): string
    {
        return '<p>ok</p><script>alert(1)</script>';
    }
}
