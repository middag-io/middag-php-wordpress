<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Settings;

use Middag\WordPress\Settings\Enum\FieldType;
use Middag\WordPress\Support\OptionSupport;

/**
 * Declarative description of one admin settings field: the persisted option
 * name, the control to render and how to sanitize it on save.
 *
 * `options` feeds Select/CheckboxList choices (`value => label`); `attributes`
 * become extra HTML attributes on the control (`placeholder`, `min`, ...);
 * `html` is the literal markup for {@see FieldType::RawHtml}.
 *
 * @api
 */
final readonly class Field
{
    /** @internal the key of what was typed in the control of a password */
    public const string TYPED = 'typed';

    /** @internal the key of the box that removes the stored password */
    public const string REMOVE = 'remove';

    /**
     * @param non-empty-string      $name       option name persisted in wp_options
     * @param array<string, string> $options    choices for Select/CheckboxList
     * @param array<string, string> $attributes extra HTML attributes for the control
     * @param null|callable         $sanitizer  save-time sanitizer; null = the type default
     */
    public function __construct(
        public string $name,
        public string $title,
        public FieldType $type = FieldType::Text,
        public mixed $default = '',
        public array $options = [],
        public string $description = '',
        public array $attributes = [],
        public mixed $sanitizer = null,
        public string $html = '',
    ) {}

    /**
     * The save-time sanitizer: the field's own, or its type default.
     *
     * The control of a {@see FieldType::Password} never shows the stored value,
     * so its form sends whether something was typed and whether the value is to
     * be removed. The sanitizer of the field gets only what was typed: with
     * nothing typed the stored value stays, and a removal saves an empty text.
     * A text saved by code, and not by the form, goes to the sanitizer as it is.
     */
    public function resolveSanitizer(): callable
    {
        $sanitizer = is_callable($this->sanitizer) ? $this->sanitizer : $this->type->defaultSanitizer();

        if ($this->type !== FieldType::Password) {
            return $sanitizer;
        }

        return function (mixed $value) use ($sanitizer): mixed {
            if (!is_array($value)) {
                return $sanitizer($value);
            }

            $typed = $value[self::TYPED] ?? '';

            if (is_string($typed) && $typed !== '') {
                return $sanitizer($typed);
            }

            return isset($value[self::REMOVE]) ? '' : OptionSupport::get($this->name, $this->default);
        };
    }
}
