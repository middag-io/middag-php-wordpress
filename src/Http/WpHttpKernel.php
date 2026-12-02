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
use Middag\Framework\Exception\MiddagAuthorizationException;
use Middag\Framework\Http\Attribute\Auth;
use Middag\Framework\Http\Contract\ControllerInterface;
use Middag\Framework\Http\HttpKernel;
use Middag\WordPress\Http\Controller\AbstractWpController;
use Middag\WordPress\Security\Attribute\Nonce;
use Middag\WordPress\Support\SecuritySupport;

/**
 * WordPress-flavored HTTP kernel.
 *
 * Extends the framework's host-agnostic {@see HttpKernel} (route matching,
 * middleware pipeline, `#[Auth]`/`#[Middleware]` attributes, argument
 * resolution) to apply the WordPress-specific {@see Nonce} attribute after
 * the framework `Auth` attribute has been processed — the counterpart of the
 * Moodle adapter's `MoodleHttpKernel`/`#[Sesskey]`.
 *
 * Only controllers that extend {@see AbstractWpController} enforce `#[Auth]`:
 * a controller outside that base that declares it is refused.
 *
 * @api
 */
final class WpHttpKernel extends HttpKernel
{
    /**
     * Refuse #[Auth] on a controller that does not extend the adapter base.
     *
     * Only {@see AbstractWpController} enforces #[Auth]: its setRequireLogin(),
     * setRequireCapabilities() and setRequireCapabilityRequirements() apply
     * the login and capability gates with WordPress. A controller that implements the contract itself, or any
     * other controller, would receive the flags and run without the checks,
     * so a declaration anywhere on its path (the class, the action method,
     * their ancestors and traits, trait aliases included) is refused.
     *
     * For the base, the capability checks wait until the framework has handed
     * over both the joined string surface and the rich requirements, so each
     * requirement is checked with the object id of its own declaration rather
     * than the string surface's single, nearest instance id. They run before
     * the nonce check, and in any case before this method returns.
     *
     * @throws LogicException when a controller outside the base declares #[Auth]
     */
    protected function applyRouteAuth(ControllerInterface $controller, string $method): void
    {
        if ($controller instanceof AbstractWpController) {
            $controller->beginRouteAuthorization();

            try {
                parent::applyRouteAuth($controller, $method);
            } finally {
                // A route that applied no platform auth (a public route) still
                // stops collecting here.
                $controller->completeRouteAuthorization();
            }

            return;
        }

        if (ControllerDeclarations::declaresOnPath($controller::class, $method, Auth::class)) {
            throw new LogicException(sprintf(
                '%s::%s declares #[Auth], but only controllers that extend %s enforce it; extend the adapter base controller.',
                $controller::class,
                $method,
                AbstractWpController::class,
            ));
        }

        parent::applyRouteAuth($controller, $method);
    }

    /**
     * Reads the `#[Nonce]` that governs the action and rejects the request
     * when the nonce it names is missing or invalid. The attribute is
     * resolved along the controller's path by {@see NonceDeclaration}: an
     * opt-out counts only in the body of the concrete class, and otherwise
     * the nearest protective declaration (method chain, then class chain and
     * traits) applies, inherited ones included.
     *
     * The nonce value is resolved from the request field named by the
     * attribute (default `_wpnonce`), falling back to the `X-WP-Nonce`
     * header. Fail-closed: a required nonce that cannot be verified aborts
     * dispatch with a 403.
     *
     * @throws MiddagAuthorizationException
     */
    protected function applyPlatformAuth(ControllerInterface $controller, string $method): void
    {
        if ($controller instanceof AbstractWpController) {
            $controller->completeRouteAuthorization();
        }

        $nonce = NonceDeclaration::of($controller::class, $method);

        if (!$nonce instanceof Nonce || !$nonce->require) {
            return;
        }

        if (!SecuritySupport::verifyNonce($this->nonceFromRequest($nonce->param), $nonce->action)) {
            throw new MiddagAuthorizationException('Invalid or missing nonce for action: ' . $nonce->action);
        }
    }

    /**
     * The nonce value carried by the current request: the named request field
     * first (WordPress form convention), then the `X-WP-Nonce` header (REST /
     * XHR convention). Superglobals are read here because this hook runs at
     * the host boundary, mirroring how `check_admin_referer()` resolves them.
     */
    private function nonceFromRequest(string $param): ?string
    {
        $value = $_REQUEST[$param] ?? $_SERVER['HTTP_X_WP_NONCE'] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }
}
