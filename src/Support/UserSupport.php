<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Support;

use Middag\WordPress\Security\Enum\CapabilityEnumInterface;
use Middag\WordPress\Security\Enum\NormalizesCapability;
use Middag\WordPress\Security\Enum\WooCommerceCapability;
use Middag\WordPress\Security\Enum\WpCapability;
use WP_User;

/**
 * Thin wrapper over WordPress's current-user / capability functions.
 *
 * Isolates `get_current_user_id`, `current_user_can`, `user_can` and
 * `wp_get_current_user`
 * so the adapter resolves identity and authorization through one seam. Degrades
 * to "anonymous / not permitted" (0, false, null) when the user API is absent,
 * which matches WP-CLI and cron contexts.
 *
 * @internal
 */
final class UserSupport
{
    use NormalizesCapability;

    /**
     * The id of the account that has the e-mail, or null when none has it.
     */
    public static function idByEmail(string $email): ?int
    {
        $user = $email === '' ? false : get_user_by('email', $email);

        return $user instanceof WP_User && $user->ID > 0 ? $user->ID : null;
    }

    /**
     * Current logged-in user ID, or 0 when anonymous or the user API is absent.
     */
    public static function currentUserId(): int
    {
        if (!function_exists('get_current_user_id')) {
            // @codeCoverageIgnoreStart
            return 0;
            // @codeCoverageIgnoreEnd
        }

        return get_current_user_id();
    }

    /**
     * Whether the current user holds a capability. Accepts a raw string or a
     * typed {@see CapabilityEnumInterface} ({@see WpCapability}
     * / {@see WooCommerceCapability}). Returns
     * false when the capability API is unavailable.
     */
    public static function currentUserCan(CapabilityEnumInterface|string $capability, mixed ...$args): bool
    {
        if (!function_exists('current_user_can')) {
            // @codeCoverageIgnoreStart
            return false;
            // @codeCoverageIgnoreEnd
        }

        return current_user_can(self::capabilityString($capability), ...$args);
    }

    /**
     * Whether a given user holds a capability (`user_can()`). Use it when the
     * user to check is not the session user, for example the user a REST
     * authenticator resolved from a token. Extra arguments are forwarded, so a
     * meta capability gets its object id. Returns false when the capability
     * API is unavailable.
     */
    public static function userCan(WP_User $user, CapabilityEnumInterface|string $capability, mixed ...$args): bool
    {
        if (!function_exists('user_can')) {
            // @codeCoverageIgnoreStart
            return false;
            // @codeCoverageIgnoreEnd
        }

        return user_can($user, self::capabilityString($capability), ...$args);
    }

    /**
     * Current user object, or null when anonymous or the user API is absent.
     */
    public static function currentUser(): ?WP_User
    {
        if (!function_exists('wp_get_current_user')) {
            // @codeCoverageIgnoreStart
            return null;
            // @codeCoverageIgnoreEnd
        }

        $user = wp_get_current_user();

        return $user->ID > 0 ? $user : null;
    }
}
