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

use PhpToken;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The WordPress stand-ins of the unit suite (tests/stubs/*.php) keep the
 * signatures of php-stubs/wordpress-stubs, the canonical stubs PHPStan reads.
 * A stand-in that drifted (a renamed parameter breaks a named argument, an
 * extra required parameter accepts a call WordPress refuses) would let a unit
 * test pass on a call that fails in a real site.
 *
 * For every function, and every method of a class, that both files declare:
 * the stand-in's parameters are the leading parameters of WordPress's, with
 * the same names, the same variadic flag, and the same required count. A
 * stand-in may leave out trailing optional parameters.
 *
 * @internal
 */
#[CoversNothing] // Runs no line of src/: it reads source, reflection or documents.
final class WpStubsSignatureParityTest extends TestCase
{
    private const string STUBS = __DIR__ . '/../stubs';

    private const string CANONICAL = __DIR__ . '/../../vendor/php-stubs/wordpress-stubs/wordpress-stubs.php';

    #[Test]
    public function theStandInsKeepTheCanonicalSignatures(): void
    {
        self::assertFileExists(self::CANONICAL, 'php-stubs/wordpress-stubs must be installed (require-dev)');

        $canonical = $this->signatures((string) file_get_contents(self::CANONICAL));
        $compared = 0;
        $drift = [];

        foreach (glob(self::STUBS . '/*.php') ?: [] as $file) {
            foreach ($this->signatures((string) file_get_contents($file)) as $name => $parameters) {
                $reference = $canonical[strtolower($name)] ?? null;

                if ($reference === null) {
                    continue;
                }

                ++$compared;
                $problem = $this->compare($parameters, $reference);

                if ($problem !== null) {
                    $drift[] = sprintf('%s %s(): %s', basename($file), $name, $problem);
                }
            }
        }

        self::assertGreaterThan(50, $compared, 'the parity check compared too few signatures');
        self::assertSame([], $drift, "Stand-ins that drifted from php-stubs/wordpress-stubs:\n" . implode("\n", $drift));
    }

    /**
     * @param list<array{name: string, optional: bool, variadic: bool}> $stub
     * @param list<array{name: string, optional: bool, variadic: bool}> $reference
     */
    private function compare(array $stub, array $reference): ?string
    {
        if (count($stub) > count($reference) && ($reference === [] || !end($reference)['variadic'])) {
            return sprintf('declares %d parameters, WordPress %d', count($stub), count($reference));
        }

        foreach ($stub as $index => $parameter) {
            $expected = $reference[$index] ?? end($reference);

            if ($expected === false || $parameter['name'] !== $expected['name']) {
                return sprintf('parameter %d is $%s, WordPress has $%s', $index + 1, $parameter['name'], $expected === false ? '?' : $expected['name']);
            }

            if ($parameter['variadic'] !== $expected['variadic']) {
                return sprintf('parameter $%s variadic flag differs', $parameter['name']);
            }
        }

        $required = static fn (array $list): int => count(array_filter($list, static fn (array $p): bool => !$p['optional'] && !$p['variadic']));

        if ($required($stub) !== $required($reference)) {
            return sprintf('requires %d parameters, WordPress %d', $required($stub), $required($reference));
        }

        return null;
    }

    /**
     * Functions ("name") and methods ("class::name") declared in a PHP file,
     * keyed in lower case, with their parameters.
     *
     * @return array<string, list<array{name: string, optional: bool, variadic: bool}>>
     */
    private function signatures(string $code): array
    {
        $tokens = array_values(array_filter(
            PhpToken::tokenize($code),
            static fn (PhpToken $token): bool => !$token->isIgnorable(),
        ));
        $count = count($tokens);
        $signatures = [];
        $depth = 0;
        $class = null;
        $classDepth = 0;

        for ($i = 0; $i < $count; ++$i) {
            $token = $tokens[$i];

            if ($token->text === '{' || $token->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                ++$depth;

                continue;
            }

            if ($token->text === '}') {
                --$depth;

                if ($class !== null && $depth === $classDepth) {
                    $class = null;
                }

                continue;
            }

            if ($token->is([T_CLASS, T_INTERFACE, T_TRAIT]) && ($tokens[$i + 1] ?? null)?->is(T_STRING) === true
                && ($tokens[$i - 1] ?? null)?->is(T_DOUBLE_COLON) !== true) {
                $class = $tokens[$i + 1]->text;
                $classDepth = $depth;

                continue;
            }

            if (!$token->is(T_FUNCTION)) {
                continue;
            }

            $j = $i + 1;

            if (($tokens[$j]->text ?? '') === '&') {
                ++$j;
            }

            if (!($tokens[$j] ?? null)?->is(T_STRING) || ($tokens[$j + 1]->text ?? '') !== '(') {
                continue; // a closure
            }

            $name = $tokens[$j]->text;
            $key = strtolower(($class !== null ? $class . '::' : '') . $name);
            [$parameters, $i] = $this->parameters($tokens, $j + 1);
            $signatures[$key] ??= $parameters;
        }

        return $signatures;
    }

    /**
     * The parameters of the list that opens at $open, and the index of its
     * closing parenthesis.
     *
     * @param list<PhpToken> $tokens
     *
     * @return array{list<array{name: string, optional: bool, variadic: bool}>, int}
     */
    private function parameters(array $tokens, int $open): array
    {
        $parameters = [];
        $current = ['name' => null, 'optional' => false, 'variadic' => false];
        $depth = 0;
        $count = count($tokens);

        for ($i = $open; $i < $count; ++$i) {
            $text = $tokens[$i]->text;

            if (in_array($text, ['(', '[', '{'], true)) {
                ++$depth;

                if ($depth === 1) {
                    continue;
                }
            }

            if (in_array($text, [')', ']', '}'], true)) {
                --$depth;

                if ($depth === 0) {
                    break;
                }
            }

            if ($depth !== 1) {
                continue;
            }

            if ($text === ',') {
                if ($current['name'] !== null) {
                    $parameters[] = $current;
                }

                $current = ['name' => null, 'optional' => false, 'variadic' => false];

                continue;
            }

            if ($tokens[$i]->is(T_ELLIPSIS)) {
                $current['variadic'] = true;
            } elseif ($tokens[$i]->is(T_VARIABLE) && $current['name'] === null) {
                $current['name'] = substr($text, 1);
            } elseif ($text === '=' && $current['name'] !== null) {
                $current['optional'] = true;
            }
        }

        if ($current['name'] !== null) {
            $parameters[] = $current;
        }

        // @var list<array{name: string, optional: bool, variadic: bool}> $parameters
        return [$parameters, $i];
    }
}
