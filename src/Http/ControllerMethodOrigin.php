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

        if (!$class->hasMethod($action) || $class->getMethod($action)->getDeclaringClass()->getName() !== $class->getName()) {
            return false;
        }

        return !self::comesFromATrait($class, $action);
    }

    /**
     * Whether a trait the class uses (nested traits included) supplies a
     * method of that name, or the class aliases a trait method to it. Names
     * compare case-insensitively, as PHP resolves them.
     *
     * @param ReflectionClass<object> $class
     */
    private static function comesFromATrait(ReflectionClass $class, string $action): bool
    {
        foreach (self::traitsOf($class) as $trait) {
            foreach ($trait->getMethods() as $method) {
                if (strcasecmp($method->getName(), $action) === 0) {
                    return true;
                }
            }
        }

        foreach ([$class, ...self::traitsOf($class)] as $holder) {
            foreach (array_keys($holder->getTraitAliases()) as $alias) {
                if (strcasecmp((string) $alias, $action) === 0) {
                    return true;
                }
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
