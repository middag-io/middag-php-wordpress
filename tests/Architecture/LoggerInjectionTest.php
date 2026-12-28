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
use Psr\Log\LoggerInterface;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;

/**
 * WP-009 rule 5: every adapter class that logs takes `LoggerInterface` by
 * constructor. No constructor makes the logger nullable or gives it a
 * default, and no class builds a logger, so every record goes through the
 * container's redacting, fail-safe chain.
 *
 * The one exception is the kernel before its container exists (the boot,
 * the version guard and the container dump) and the version notice it runs
 * with: they write through the framework's `ErrorLogFallbackLogger`.
 *
 * @internal
 */
#[CoversNothing] // Runs no line of src/: it reads source, reflection or documents.
final class LoggerInjectionTest extends TestCase
{
    /** @var list<string> files under src/ that may build a logger: the one of what runs without a container, with its filter */
    private const array BEFORE_THE_CONTAINER = ['Logging/LoggerWithoutContainer.php'];

    /**
     * It writes no log: the console uses the public redactor of the framework,
     * which is a logger, to hide the secrets of the text it prints.
     */
    private const array WRITES_NO_LOG = ['Bus/MessengerConsole.php' => 'RedactingLogger'];

    #[Test]
    public function noAdapterClassDefaultsALogger(): void
    {
        $found = [];

        foreach (SourceTokens::all() as $file => $tokens) {
            $class = $this->className($tokens);

            if ($class === null || !class_exists($class) && !interface_exists($class) && !trait_exists($class)) {
                continue;
            }

            $constructor = (new ReflectionClass($class))->getConstructor();

            if (!$constructor instanceof ReflectionMethod || $constructor->getDeclaringClass()->getName() !== $class) {
                continue;
            }

            foreach ($constructor->getParameters() as $parameter) {
                $type = $parameter->getType();

                if (!$type instanceof ReflectionNamedType || $type->getName() !== LoggerInterface::class) {
                    continue;
                }

                if ($type->allowsNull() || $parameter->isDefaultValueAvailable()) {
                    $found[] = sprintf('%s: $%s is %s', $file, $parameter->getName(), $type->allowsNull() ? 'nullable' : 'defaulted');
                }
            }
        }

        self::assertSame([], $found, 'A class that logs takes LoggerInterface by constructor, with no null and no default.');
    }

    #[Test]
    public function onlyTheKernelBeforeItsContainerBuildsALogger(): void
    {
        $found = [];
        $builders = [];

        foreach (SourceTokens::all() as $file => $tokens) {
            foreach ($tokens as $i => $token) {
                if (!$token->is(T_NEW)) {
                    continue;
                }

                $name = $this->nextName($tokens, $i);

                if ($name === null || !str_ends_with($name, 'Logger')) {
                    continue;
                }

                if (\in_array($file, self::BEFORE_THE_CONTAINER, true)) {
                    $builders[$file] = true;

                    continue;
                }

                if (self::WRITES_NO_LOG === [$file => $name]) {
                    continue;
                }

                $found[] = sprintf('%s:%d builds %s', $file, $token->line, $name);
            }
        }

        self::assertSame([], $found, 'Only the kernel before its container builds a logger (WP-009, rule 5).');
        self::assertSame(self::BEFORE_THE_CONTAINER, array_keys($builders), 'the exception never outlives the code');
    }

    /**
     * @param list<PhpToken> $tokens
     *
     * @return null|class-string
     */
    private function className(array $tokens): ?string
    {
        $namespace = '';

        foreach ($tokens as $i => $token) {
            if ($token->is(T_NAMESPACE)) {
                $namespace = (string) SourceTokens::next($tokens, $i)?->text;
            }

            if ($token->is([T_CLASS]) && SourceTokens::previous($tokens, $i)?->is(T_DOUBLE_COLON) !== true) {
                $name = SourceTokens::next($tokens, $i);

                if ($name?->is(T_STRING) === true) {
                    // @var class-string
                    return $namespace . '\\' . $name->text;
                }
            }
        }

        return null;
    }

    /**
     * @param list<PhpToken> $tokens
     */
    private function nextName(array $tokens, int $index): ?string
    {
        $next = SourceTokens::next($tokens, $index);

        return $next?->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED]) === true ? ltrim($next->text, '\\') : null;
    }
}
