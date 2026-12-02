<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      Michael Meneses <michael@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Http;

use ReflectionClass;
use ReflectionMethod;

/**
 * Tells whether a controller action is written in the body of the concrete
 * class itself, as opposed to inherited from a parent or imported from a trait.
 *
 * An opt-out (`#[Auth(login: false)]`, `#[Nonce(require: false)]`) only counts
 * on such a method: a controller that merely inherits or imports one never
 * opens a route by accident.
 *
 * @internal
 */
final class ControllerMethodOrigin
{
    /**
     * @param class-string $controllerClass
     */
    public static function isDeclaredInBody(string $controllerClass, string $action): bool
    {
        $class = new ReflectionClass($controllerClass);

        if (!$class->hasMethod($action)) {
            return false;
        }

        $method = $class->getMethod($action);

        if ($method->getDeclaringClass()->getName() !== $class->getName()) {
            return false;
        }

        return !self::importedFromTrait($class, $method);
    }

    /**
     * Whether the method, as the class sees it, is a trait method copied into
     * the class rather than one the class writes itself: the same function as
     * a method of that name on a trait the class uses (nested traits
     * included), or as the trait method aliased to that name. A method the
     * class rewrites in its own body over a trait method is the class's own.
     * Names compare case-insensitively, as PHP resolves them.
     *
     * @param ReflectionClass<object> $class
     */
    private static function importedFromTrait(ReflectionClass $class, ReflectionMethod $method): bool
    {
        $traits = self::traitsOf($class);
        $candidates = [];

        foreach ([$class, ...$traits] as $holder) {
            foreach ($holder->getTraitAliases() as $alias => $original) {
                if (strcasecmp((string) $alias, $method->getName()) === 0) {
                    $candidates[] = explode('::', $original, 2);
                }
            }
        }

        foreach ($traits as $trait) {
            $candidates[] = [$trait->getName(), $method->getName()];
        }

        foreach ($candidates as [$trait, $name]) {
            if (!method_exists($trait, $name)) {
                continue;
            }

            $source = new ReflectionMethod($trait, $name);

            // A trait method copied into the class keeps the trait's file and
            // position; a method the class writes itself does not.
            if ($source->getFileName() === $method->getFileName()
                && $source->getStartLine() === $method->getStartLine()
                && $source->getEndLine() === $method->getEndLine()) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param ReflectionClass<object> $class
     *
     * @return list<ReflectionClass<object>>
     */
    private static function traitsOf(ReflectionClass $class): array
    {
        $traits = [];

        foreach ($class->getTraits() as $trait) {
            $traits[] = $trait;
            array_push($traits, ...self::traitsOf($trait));
        }

        return $traits;
    }
}
