<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Security\Fixture;

use Middag\Framework\Http\Attribute\Auth;
use Middag\Framework\Http\Attribute\Csrf;

/**
 * The domain actions that the callbacks of a product name: each carries the
 * declaration `WpCallbackGate` reads. The bodies never run; the callback
 * runs its own body on a grant.
 *
 * @internal
 */
final class CallbackActions
{
    #[Auth(capabilities: ['orders.view'])]
    public function approve(): void {}

    #[Auth(capabilities: ['orders.view'])]
    #[Csrf(id: 'approve-link')]
    public function approveLink(): void {}

    #[Auth]
    public function loginOnly(): void {}

    #[Auth(login: false)]
    public function badge(): void {}

    #[Auth(capabilities: ['orders.view'])]
    #[Csrf(disabled: true)]
    public function exemptRead(): void {}

    /** The named action of a Settings page. */
    #[Auth(capabilities: ['orders.view'])]
    public function settingsPage(): void {}
}
