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

use Middag\Framework\Http\Security\Conformance\AccessConformanceTestCase;
use PhpToken;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * WP-006 rule 4: a kit subclass supplies the factories and the capability
 * methods of the kit class and nothing else. Found by the kit class it
 * extends anywhere under `tests/`, neither it, nor a parent of it under
 * `tests/`, nor a trait it uses calls a skip or an incomplete marker, throws
 * a skip, carries a `#[Requires*]` attribute or a `@requires` annotation, or
 * overrides a clause (a `#[Test]` or `final` method) of the kit.
 *
 * @internal
 */
#[CoversNothing]
final class NoSkippedClauseTest extends TestCase
{
    /** @var list<string> */
    private const array SKIP_CALLS = ['marktestskipped', 'marktestincomplete'];

    /**
     * Rule 4's one known exception: the access kits skip the string and UUID
     * ids of `theIdKeepsItsTypeForAnIntegerAndForAUuid`, because a WordPress
     * user id is an integer, until the framework floor reaches the release
     * whose kit lets a host declare its id type. From that floor the
     * exception is closed and the skip is a violation.
     */
    private const string ID_TYPE_FLOOR = '2.0.0-rc.14';

    private const string ID_TYPE_KIT = AccessConformanceTestCase::class;

    private const string ID_TYPE_METHOD = 'actAsUser';

    #[Test]
    public function noKitSubclassSkipsAClause(): void
    {
        $subclasses = ConformanceKit::subclasses(ConformanceKit::pieces());
        self::assertGreaterThan(15, \count($subclasses), 'too few kit subclasses found under tests/: the scan is broken');

        $idTypeExceptionOpen = version_compare($this->frameworkFloor(), self::ID_TYPE_FLOOR, '<');
        $violations = [];

        foreach ($subclasses as $subclass) {
            $allowIdSkip = $idTypeExceptionOpen && $subclass->isSubclassOf(self::ID_TYPE_KIT);

            foreach ($this->sourcesOf($subclass) as $file) {
                foreach ($this->skipsIn($file, $allowIdSkip) as $skip) {
                    $violations[] = $skip;
                }
            }

            foreach ($this->overriddenClauses($subclass) as $override) {
                $violations[] = $override;
            }
        }

        self::assertSame([], array_values(array_unique($violations)), 'a kit subclass skips, marks incomplete or overrides a clause (WP-006 rule 4)');
    }

    /**
     * The files under `tests/` that make up a kit subclass: its own, those
     * of its parents under `tests/` and those of every trait they use.
     *
     * @param ReflectionClass<object> $class
     *
     * @return list<string>
     */
    private function sourcesOf(ReflectionClass $class): array
    {
        $files = [];
        $pending = [$class];

        while ([] !== $pending) {
            $current = array_shift($pending);
            if (!ConformanceKit::isUnderTests($current->getFileName())) {
                continue;
            }

            $files[] = (string) $current->getFileName();
            array_push($pending, ...array_values($current->getTraits()));

            $parent = $current->getParentClass();
            if (false !== $parent) {
                $pending[] = $parent;
            }
        }

        return array_values(array_unique($files));
    }

    /**
     * @return list<string>
     */
    private function skipsIn(string $file, bool $allowIdSkip): array
    {
        $tokens = PhpToken::tokenize((string) file_get_contents($file));
        $relative = substr((string) realpath($file), \strlen((string) realpath(\dirname(__DIR__, 2))) + 1);
        $found = [];
        $function = null;

        foreach ($tokens as $i => $token) {
            if ($token->is(T_FUNCTION)) {
                $function = SourceTokens::next($tokens, $i)?->text;
            }

            if ($token->is(T_DOC_COMMENT) && 1 === preg_match('/@requires\b/', $token->text)) {
                $found[] = \sprintf('%s:%d @requires annotation', $relative, $token->line);
            }

            if ($token->is(T_ATTRIBUTE)) {
                foreach ($this->attributeNames($tokens, $i) as $name) {
                    $parts = explode('\\', $name);
                    if (str_starts_with(end($parts), 'Requires')) {
                        $found[] = \sprintf('%s:%d #[%s]', $relative, $token->line, $name);
                    }
                }
            }

            if ($token->is(T_NEW)) {
                $class = SourceTokens::next($tokens, $i);
                $parts = explode('\\', (string) $class?->text);
                if ($class instanceof PhpToken && 1 === preg_match('/^(Skipped|Incomplete)/', end($parts))) {
                    $found[] = \sprintf('%s:%d new %s', $relative, $token->line, $class->text);
                }
            }

            if (!$token->is(T_STRING) || !\in_array(strtolower($token->text), self::SKIP_CALLS, true) || '(' !== SourceTokens::next($tokens, $i)?->text) {
                continue;
            }

            if ($allowIdSkip && self::ID_TYPE_METHOD === $function && 'marktestskipped' === strtolower($token->text)) {
                continue;
            }

            $found[] = \sprintf('%s:%d %s() in %s()', $relative, $token->line, $token->text, $function ?? '(file scope)');
        }

        return $found;
    }

    /**
     * The names at the top level of one `#[...]` group.
     *
     * @param list<PhpToken> $tokens
     *
     * @return list<string>
     */
    private function attributeNames(array $tokens, int $index): array
    {
        $names = [];
        $depth = 0;

        for ($i = $index + 1, $n = \count($tokens); $i < $n; ++$i) {
            $text = $tokens[$i]->text;
            if ('(' === $text || '[' === $text) {
                ++$depth;
            } elseif (')' === $text) {
                --$depth;
            } elseif (']' === $text) {
                if (0 === $depth) {
                    break;
                }

                --$depth;
            } elseif (0 === $depth && $tokens[$i]->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])) {
                $names[] = ltrim($text, '\\');
            }
        }

        return $names;
    }

    /**
     * The clauses of the kit (methods marked `#[Test]`, `final`, or named
     * `test*`, declared outside `tests/`) that a class under `tests/`
     * declares again.
     *
     * @param ReflectionClass<object> $subclass
     *
     * @return list<string>
     */
    private function overriddenClauses(ReflectionClass $subclass): array
    {
        $clauses = [];
        for ($parent = $subclass->getParentClass(); false !== $parent; $parent = $parent->getParentClass()) {
            if (ConformanceKit::isUnderTests($parent->getFileName()) || TestCase::class === $parent->getName()) {
                continue;
            }

            foreach ($parent->getMethods() as $method) {
                if ($method->getDeclaringClass()->getName() === $parent->getName()
                    && ($method->isFinal() || [] !== $method->getAttributes(Test::class) || str_starts_with($method->getName(), 'test'))) {
                    $clauses[$method->getName()] = $parent->getName();
                }
            }
        }

        $found = [];
        foreach ($subclass->getMethods() as $method) {
            if (isset($clauses[$method->getName()]) && ConformanceKit::isUnderTests($method->getDeclaringClass()->getFileName())) {
                $found[] = \sprintf('%s::%s() overrides the clause of %s', $method->getDeclaringClass()->getName(), $method->getName(), $clauses[$method->getName()]);
            }
        }

        return $found;
    }

    /**
     * The lowest `middag-io/framework` version that composer.json accepts.
     */
    private function frameworkFloor(): string
    {
        $composer = json_decode((string) file_get_contents(\dirname(__DIR__, 2) . '/composer.json'), true);
        $constraint = \is_array($composer) && \is_array($composer['require'] ?? null) ? (string) ($composer['require']['middag-io/framework'] ?? '') : '';
        self::assertSame(1, preg_match('/^[\^~>=v]*(\d+\.\d+\.\d+(?:-[\w.]+)?)/', $constraint, $match), 'the framework constraint of composer.json was not read: ' . $constraint);

        return $match[1];
    }
}
