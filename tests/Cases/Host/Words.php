<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Cases\Host;

/**
 * The words of the library that a case writes in another way: all of them, and
 * nowhere else. No case here is about the word. What is not in a list stays as
 * the library said it, so another answer never passes for the one of the case.
 */
final class Words
{
    /** The environment `production` of WordPress has this name in the library. */
    public const array ENVIRONMENTS = ['prod' => 'production'];

    /** The error that nobody expected, in the set `signal`. */
    public const array REPORTED = ['server_error' => 'internal_error'];

    /** The codes of an answer, in the set `integration`. */
    public const array ANSWERED = ['server_error' => 'internal', 'validation.not_blank' => 'required'];

    /** The library has one sentence for each of these, and the product writes its own. */
    public const array SENTENCES = [
        'Server Error' => 'It failed on our side. Tell us the number of the request.',
        'Validation failed' => 'Something in the request is missing or wrong. The list says what.',
    ];

    /** What a line of the log has in the place of what it hides or cannot read. */
    public const array MARKS = ['[REDACTED]' => '[redacted]', '[unreadable]' => '[unreadable]'];

    /** The option that confirms, which the commands of the library take from Symfony. */
    public const array OPTIONS = ['--force' => '--yes'];

    /** @param array<string, string> $words */
    public static function of(array $words, ?string $said): ?string
    {
        return $words[$said] ?? $said;
    }
}
