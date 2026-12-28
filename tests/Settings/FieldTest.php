<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Settings;

use Middag\WordPress\Settings\Enum\FieldType;
use Middag\WordPress\Settings\Field;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
final class FieldTest extends TestCase
{
    #[Test]
    public function resolveSanitizerReturnsTheCustomCallableWhenProvided(): void
    {
        $custom = static fn (mixed $value): string => 'sanitized:' . $value;

        $field = new Field(name: 'opt', title: 'Option', sanitizer: $custom);

        $resolved = $field->resolveSanitizer();

        self::assertSame($custom, $resolved);
        self::assertSame('sanitized:x', $resolved('x'));
    }

    #[Test]
    public function resolveSanitizerFallsBackToTheTypeDefaultWhenNull(): void
    {
        $field = new Field(name: 'opt', title: 'Option', type: FieldType::Text);

        self::assertIsCallable($field->resolveSanitizer());
    }

    #[Test]
    public function aPasswordKeepsChangesOrRemovesTheStoredValue(): void
    {
        $GLOBALS['__wp_test_options'] = ['acme_key' => 'stored'];

        try {
            $save = (new Field('acme_key', 'Key', FieldType::Password, sanitizer: static fn (mixed $value): string => 'clean:' . (\is_string($value) ? $value : '?')))->resolveSanitizer();

            self::assertSame('stored', $save(['typed' => '']), 'Nothing typed keeps it.');
            self::assertSame('stored', $save([]));
            self::assertSame('stored', $save(['typed' => ['x']]));
            self::assertSame('clean:new', $save(['typed' => 'new']));
            self::assertSame('clean:new', $save(['typed' => 'new', 'remove' => '1']), 'What was typed wins.');
            self::assertSame('', $save(['typed' => '', 'remove' => '1']));
            self::assertSame('clean:', $save(''), 'A text saved by code is not a form.');
        } finally {
            unset($GLOBALS['__wp_test_options']);
        }
    }

    #[Test]
    public function resolveSanitizerIgnoresANonCallableSanitizerValue(): void
    {
        $field = new Field(name: 'opt', title: 'Option', type: FieldType::Text, sanitizer: 'not-a-callable-fn-xyz');

        self::assertIsCallable($field->resolveSanitizer());
    }
}
