<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Architecture;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * PHPUnit is a suggested dependency, there only for the conformance test
 * cases a plugin extends: the purity gate allows `PHPUnit\Framework` in
 * the whole of `src/`, so this test keeps it to the files under a
 * `Conformance/` directory. A runtime class that named PHPUnit would fail
 * on a site without it.
 *
 * @internal
 */
#[CoversNothing] // Runs no line of src/: it reads source, reflection or documents.
final class PhpUnitOnlyInConformanceTest extends TestCase
{
    #[Test]
    public function onlyConformanceFilesNamePhpUnit(): void
    {
        $offenders = [];
        $conformance = [];

        foreach (SourceTokens::all() as $file => $tokens) {
            foreach ($tokens as $token) {
                $text = match (true) {
                    $token->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED]) => ltrim($token->text, '\\'),
                    $token->is(T_CONSTANT_ENCAPSED_STRING) => ltrim(trim($token->text, '\'"'), '\\'),
                    default => '',
                };

                if (strcasecmp(explode('\\', $text)[0], 'PHPUnit') !== 0) {
                    continue;
                }

                if (str_contains('/' . $file, '/Conformance/')) {
                    $conformance[$file] = true;
                } else {
                    $offenders[] = $file . ':' . $token->line . ' ' . $token->text;
                }
            }
        }

        self::assertSame([], $offenders, 'PHPUnit is named outside a Conformance/ directory of src/.');
        self::assertNotSame([], $conformance, 'The scan finds the PHPUnit imports of the conformance test cases.');
    }
}
