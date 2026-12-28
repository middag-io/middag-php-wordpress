<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Domain\User;

/**
 * @api
 */
final class UserMeta
{
    /** The logins of the user, and the network the user was last seen in. */
    private const array OF_WORDPRESS = ['session_tokens', 'community-events-location'];

    /**
     * Get a single user meta value.
     */
    public function get(int $userId, string $key, mixed $default = null): mixed
    {
        $value = get_user_meta($userId, $key, true);

        return $value !== '' ? $value : $default;
    }

    /**
     * Every meta of a user, without what WordPress keeps there for itself:
     * the keys that start with `_` or `wp_`, the logins of the user with their
     * tokens and addresses, the network the user was last seen in, and the
     * roles of the user on a site with another table prefix. Read one of those
     * by its name with {@see get()}.
     */
    public function getAll(int $userId): array
    {
        $raw = get_user_meta($userId);
        if (!is_array($raw)) {
            return [];
        }

        $result = [];
        foreach ($raw as $key => $values) {
            if (str_starts_with($key, 'wp_')) {
                continue;
            }
            if (str_starts_with($key, '_')) {
                continue;
            }
            if (\in_array($key, self::OF_WORDPRESS, true) || preg_match('/_(?:capabilities|user_level)$/D', $key) === 1) {
                continue;
            }
            $result[$key] = maybe_unserialize($values[0] ?? '');
        }

        return $result;
    }

    /**
     * Set a user meta value.
     */
    public function set(int $userId, string $key, mixed $value): void
    {
        update_user_meta($userId, $key, $value);
    }

    /**
     * Set multiple meta values at once.
     */
    public function setBatch(int $userId, array $data): void
    {
        // WordPress counts users from 1; id 0 or below addresses no user, and
        // delete_user_meta() would only answer false.
        if ($userId < 1) {
            return;
        }

        foreach ($data as $key => $value) {
            if ($value === null) {
                delete_user_meta($userId, $key);
            } else {
                update_user_meta($userId, $key, $value);
            }
        }
    }

    /**
     * Delete a user meta key.
     */
    public function delete(int $userId, string $key): void
    {
        // WordPress counts users from 1; id 0 or below addresses no user, and
        // delete_user_meta() would only answer false.
        if ($userId < 1) {
            return;
        }

        delete_user_meta($userId, $key);
    }

    /**
     * Check if a user meta key exists.
     */
    public function has(int $userId, string $key): bool
    {
        return metadata_exists('user', $userId, $key);
    }
}
