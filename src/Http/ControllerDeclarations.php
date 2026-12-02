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

use LogicException;
use ReflectionClass;
use ReflectionMethod;

/**
 * Walks the declarations an attribute can sit on along a controller's path:
 * the class chain, the traits of each class and every declaration of the
 * action method. Shared by the readers of `#[Auth]`, `#[Middleware]` and
 * `#[Nonce]`, so that they see the same path and refuse the same
 * declarations on an interface.
 *
 * @internal
 */
final class ControllerDeclarations
{
    /**
     * The traits a class uses, including the traits those traits use.
     *
     * @param ReflectionClass<object> $class
     *
     * @return list<ReflectionClass<object>>
     */
    public static function traitsOf(ReflectionClass $class): array
    {
        $traits = [];

        foreach ($class->getTraits() as $trait) {
            $traits[] = $trait;
            array_push($traits, ...self::traitsOf($trait));
        }

        return $traits;
    }

    /**
     * The controller's class hierarchy, the root ancestor first and the
     * concrete class last.
     *
     * @param class-string $controllerClass
     *
     * @return list<ReflectionClass<object>>
     */
    public static function classChain(string $controllerClass): array
    {
        $chain = [];

        for ($class = new ReflectionClass($controllerClass); $class instanceof ReflectionClass; $class = $class->getParentClass()) {
            array_unshift($chain, $class);
        }

        return $chain;
    }

    /**
     * Every declaration of the action method on the controller's path, the
     * root-most first and the executed method last: for each class from the
     * root ancestor down, the method of each of its traits (nested traits
     * included, and a trait method aliased to the action name) then the
     * method the class itself declares; finally the executed method.
     *
     * @param class-string $controllerClass
     *
     * @return list<ReflectionMethod>
     */
    public static function methodDeclarations(string $controllerClass, string $action): array
    {
        $declarations = [];

        foreach (self::classChain($controllerClass) as $class) {
            foreach ([...self::traitsOf($class), $class] as $holder) {
                if ($holder !== $class && $holder->hasMethod($action)) {
                    $declarations[] = $holder->getMethod($action);
                }

                foreach ($holder->getTraitAliases() as $alias => $original) {
                    if (strcasecmp((string) $alias, $action) === 0 && str_contains($original, '::')) {
                        [$trait, $name] = explode('::', $original, 2);

                        if (trait_exists($trait) && method_exists($trait, $name)) {
                            $declarations[] = new ReflectionMethod($trait, $name);
                        }
                    }
                }
            }

            if ($class->hasMethod($action) && $class->getMethod($action)->getDeclaringClass()->getName() === $class->getName()) {
                $declarations[] = $class->getMethod($action);
            }
        }

        $declarations[] = new ReflectionMethod($controllerClass, $action);

        return $declarations;
    }

    /**
     * Whether an attribute is declared anywhere on a controller: on any class
     * of its hierarchy, on any trait those classes use (nested traits
     * included), on any interface it implements, or on any method of them.
     * For a registrar that never reads the attribute and must refuse it
     * instead of ignoring it.
     *
     * @param class-string         $controllerClass
     * @param class-string<object> $attribute
     */
    public static function declaresAnywhere(string $controllerClass, string $attribute): bool
    {
        $holders = [];

        foreach (self::classChain($controllerClass) as $class) {
            array_push($holders, $class, ...self::traitsOf($class));
        }

        array_push($holders, ...array_values((new ReflectionClass($controllerClass))->getInterfaces()));

        foreach ($holders as $holder) {
            if ($holder->getAttributes($attribute) !== []) {
                return true;
            }

            foreach ($holder->getMethods() as $method) {
                if ($method->getAttributes($attribute) !== []) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether an attribute is declared on the path of one action: on any class
     * of the controller's hierarchy or a trait they use (nested traits
     * included), or on any declaration of the action method
     * ({@see methodDeclarations()}, trait aliases included).
     *
     * @param class-string         $controllerClass
     * @param class-string<object> $attribute
     */
    public static function declaresOnPath(string $controllerClass, string $action, string $attribute): bool
    {
        foreach (self::classChain($controllerClass) as $class) {
            foreach ([$class, ...self::traitsOf($class)] as $holder) {
                if ($holder->getAttributes($attribute) !== []) {
                    return true;
                }
            }
        }

        foreach (self::methodDeclarations($controllerClass, $action) as $declaration) {
            if ($declaration->getAttributes($attribute) !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * Refuses an attribute (`#[Auth]`, `#[Middleware]` or `#[Nonce]`) declared on an
     * interface the controller implements, on the interface itself or on the
     * action method: an interface cannot carry the guard of its
     * implementations, and ignoring it would fail open.
     *
     * @param class-string         $controllerClass
     * @param class-string<object> $attribute
     *
     * @throws LogicException
     */
    public static function refuseInterfaceAttribute(string $controllerClass, string $action, string $attribute): void
    {
        foreach ((new ReflectionClass($controllerClass))->getInterfaces() as $interface) {
            $declared = $interface->getAttributes($attribute) !== []
                || ($interface->hasMethod($action) && $interface->getMethod($action)->getAttributes($attribute) !== []);

            if ($declared) {
                throw new LogicException(sprintf('#[%s] on interface %s is not supported: declare it on the controller, its parent classes or their traits.', (new ReflectionClass($attribute))->getShortName(), $interface->getName()));
            }
        }
    }
}
