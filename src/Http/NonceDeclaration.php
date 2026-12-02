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

use Middag\WordPress\Security\Attribute\Nonce;
use ReflectionClass;
use ReflectionMethod;

/**
 * Resolves the `#[Nonce]` that governs a controller action.
 *
 * The method's attribute wins over the class's. An opt-out
 * (`#[Nonce(require: false)]`) on the method only counts when the concrete
 * class writes that method in its own body ({@see ControllerMethodOrigin}):
 * an inherited, trait-imported or aliased opt-out is ignored and the class
 * attribute applies instead. A named nonce on the method, which protects, is
 * always kept. The class attribute is the concrete class's own (PHP does not
 * inherit attributes).
 *
 * @internal
 */
final class NonceDeclaration
{
    /**
     * @param class-string $controllerClass
     */
    public static function of(string $controllerClass, string $action): ?Nonce
    {
        $attributes = method_exists($controllerClass, $action)
            ? (new ReflectionMethod($controllerClass, $action))->getAttributes(Nonce::class)
            : [];

        if ($attributes !== [] && !$attributes[0]->newInstance()->require && !ControllerMethodOrigin::isDeclaredInBody($controllerClass, $action)) {
            $attributes = [];
        }

        if ($attributes === []) {
            $attributes = (new ReflectionClass($controllerClass))->getAttributes(Nonce::class);
        }

        return $attributes === [] ? null : $attributes[0]->newInstance();
    }
}
