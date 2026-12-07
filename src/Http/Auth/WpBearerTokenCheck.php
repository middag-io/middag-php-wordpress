<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Http\Auth;

use Closure;
use LogicException;
use Middag\WordPress\Runtime\WpPluginOptions;

/**
 * Carries the plugin's `bearerTokenCheck` to {@see WpAuthenticator} at run
 * time (WP-008, rule 7).
 *
 * The check is a closure of {@see WpPluginOptions}, and a dumped container
 * cannot hold a closure. The container builds this holder with no argument
 * and hands the authenticator a closure over {@see __invoke()}, a call the
 * dump can express; the base kernel binds the plugin's closure once, right
 * after it has the container, on the cold and on the warm path, before
 * anything reads the authenticator. Unbound, or bound to null, it answers
 * no user, so a `Bearer` header is never stateless without the plugin's own
 * check.
 *
 * @internal
 */
final class WpBearerTokenCheck
{
    private ?Closure $check = null;

    private bool $bound = false;

    /**
     * The plugin's answer to "which user did the token of this request
     * authenticate": the id its check returns when it is a positive integer,
     * null for anything else. Its exception reaches the authenticator, which
     * logs it and answers "not stateless".
     */
    public function __invoke(): ?int
    {
        $user = $this->check instanceof Closure ? ($this->check)() : null;

        return \is_int($user) && $user > 0 ? $user : null;
    }

    /**
     * @param null|Closure(): ?int $check the plugin's `bearerTokenCheck`
     *
     * @throws LogicException when the check is already bound
     */
    public function bind(?Closure $check): void
    {
        if ($this->bound) {
            throw new LogicException('The bearer token check is bound once, by the base kernel at boot.');
        }

        $this->bound = true;
        $this->check = $check;
    }
}
