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
use Middag\WordPress\Security\Attribute\Nonce;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionMethod;

/**
 * Resolves the `#[Nonce]` that governs a controller action, along the same
 * path the REST kernel reads `#[Auth]` on.
 *
 * - An opt-out (`#[Nonce(require: false)]`) counts only in the body of the
 *   concrete class: on the executed method when the class writes it itself
 *   ({@see ControllerMethodOrigin}), which then decides alone, or on the
 *   class itself, and then only when no protective method-level declaration
 *   exists on the path. An inherited, trait or aliased opt-out is ignored.
 * - Otherwise the nearest protective `#[Nonce('action')]` applies: first on
 *   the declarations of the action method (the executed one, then the same
 *   method on its traits, aliases and ancestors), then on the classes (the
 *   concrete class and its traits, then each ancestor and its traits).
 * - Null when no protective declaration exists on the path.
 * - A `#[Nonce]` on an implemented interface (on the interface or on its
 *   method) is refused with a LogicException instead of being ignored.
 *
 * One nonce is checked per request, so the nearest declaration wins instead
 * of every declaration applying.
 *
 * @internal
 */
final class NonceDeclaration
{
    /**
     * @param class-string $controllerClass
     *
     * @throws LogicException when an implemented interface declares #[Nonce]
     */
    public static function of(string $controllerClass, string $action): ?Nonce
    {
        ControllerDeclarations::refuseInterfaceAttribute($controllerClass, $action, Nonce::class);

        $hasAction = method_exists($controllerClass, $action);

        if ($hasAction && ControllerMethodOrigin::isDeclaredInBody($controllerClass, $action)) {
            $own = self::first((new ReflectionMethod($controllerClass, $action))->getAttributes(Nonce::class));

            if ($own instanceof Nonce && !$own->require) {
                return $own;
            }
        }

        if ($hasAction) {
            foreach (array_reverse(ControllerDeclarations::methodDeclarations($controllerClass, $action)) as $declaration) {
                $methodLevel = self::firstProtective($declaration->getAttributes(Nonce::class));

                if ($methodLevel instanceof Nonce) {
                    return $methodLevel;
                }
            }
        }

        $concrete = self::first((new ReflectionClass($controllerClass))->getAttributes(Nonce::class));

        if ($concrete instanceof Nonce && !$concrete->require) {
            return $concrete;
        }

        foreach (array_reverse(ControllerDeclarations::classChain($controllerClass)) as $class) {
            $classLevel = self::firstProtective([
                ...$class->getAttributes(Nonce::class),
                ...self::traitAttributes($class),
            ]);

            if ($classLevel instanceof Nonce) {
                return $classLevel;
            }
        }

        return null;
    }

    /**
     * @param list<ReflectionAttribute<Nonce>> $attributes
     */
    private static function first(array $attributes): ?Nonce
    {
        return $attributes === [] ? null : $attributes[0]->newInstance();
    }

    /**
     * @param list<ReflectionAttribute<Nonce>> $attributes
     */
    private static function firstProtective(array $attributes): ?Nonce
    {
        foreach ($attributes as $attribute) {
            $nonce = $attribute->newInstance();

            if ($nonce->require) {
                return $nonce;
            }
        }

        return null;
    }

    /**
     * @param ReflectionClass<object> $class
     *
     * @return list<ReflectionAttribute<Nonce>>
     */
    private static function traitAttributes(ReflectionClass $class): array
    {
        $attributes = [];

        foreach (ControllerDeclarations::traitsOf($class) as $trait) {
            array_push($attributes, ...$trait->getAttributes(Nonce::class));
        }

        return $attributes;
    }
}
