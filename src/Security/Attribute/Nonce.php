<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      Michael Meneses <michael@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Security\Attribute;

use Attribute;
use InvalidArgumentException;
use Middag\WordPress\Admin\AdminRouteRegistrar;
use Middag\WordPress\Http\Security\CsrfGuard;
use Middag\WordPress\Http\WpHttpKernel;

/**
 * Declares the WordPress nonce a controller action (or every action of a
 * controller) must carry, or opts it out of the admin default.
 *
 * Admin pages served by {@see AdminRouteRegistrar}
 * verify the component nonce on every POST, PUT, PATCH and DELETE by default
 * (the action {@see CsrfGuard::nonceAction()},
 * the same value the Inertia adapter shares as `csrf_token`). This attribute
 * changes that per action or per class. It is resolved along the
 * controller's path: the nearest protective declaration applies (the action
 * method and its declarations on traits, aliases and ancestors first, then
 * the classes and their traits), and an opt-out counts only in the body of
 * the concrete class. A declaration on an implemented interface is refused
 * with a LogicException:
 *
 * - `#[Nonce('my_action')]` requires a nonce for `my_action` instead. The
 *   WordPress counterpart of the Moodle adapter's `#[Sesskey]`:
 *   {@see WpHttpKernel} reads it after the framework
 *   `#[Auth]` attribute, resolves the nonce from the request (`$param` request
 *   field, then the `X-WP-Nonce` header) and rejects the request with a 403
 *   when verification fails. On routes outside the admin pages this attribute
 *   is the only nonce check.
 * - `#[Nonce(require: false)]` turns the nonce check off for that action or
 *   controller, including the admin default. Use it only for a request that
 *   cannot carry a nonce and is authenticated another way.
 *
 * @api
 */
#[Attribute(Attribute::TARGET_METHOD | Attribute::TARGET_CLASS)]
final readonly class Nonce
{
    /**
     * @throws InvalidArgumentException when a required nonce names no action
     */
    public function __construct(
        public string $action = '',
        public string $param = '_wpnonce',
        public bool $require = true,
    ) {
        if ($this->require && $this->action === '') {
            throw new InvalidArgumentException('A required #[Nonce] needs an action; use #[Nonce(require: false)] to opt out.');
        }
    }
}
