<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Cases\Cache;

use Middag\Framework\Tests\Cases\Cache\App\src\Store;
use RuntimeException;
use WP_Object_Cache;

/**
 * What a site with a cache server has in the place of the cache of WordPress
 * (`object-cache.php`): the entries of the plugin are in {@see Store}, which every
 * request sees, and what WordPress keeps for itself ends with the request.
 *
 * As the ones that exist, it does not throw when the server is down: it answers false.
 */
final class ObjectCache extends WP_Object_Cache
{
    private const array GROUPS = ['proof', 'another'];

    public function get($key, $group = 'default', $force = false, &$found = null)
    {
        if (!in_array($group, self::GROUPS, true)) {
            return parent::get($key, $group, $force, $found);
        }

        $value = self::ask(static fn (): ?string => Store::get("{$group}:{$key}"));
        $found = is_string($value);

        return $found ? unserialize($value) : false;
    }

    public function set($key, $data, $group = 'default', $expire = 0)
    {
        return in_array($group, self::GROUPS, true)
            ? self::ask(static function () use ($key, $data, $group, $expire): bool {
                Store::set("{$group}:{$key}", serialize($data), (int) $expire);

                return true;
            })
            : parent::set($key, $data, $group, $expire);
    }

    public function delete($key, $group = 'default', $deprecated = false)
    {
        return in_array($group, self::GROUPS, true)
            ? self::ask(static function () use ($key, $group): bool {
                $there = Store::get("{$group}:{$key}") !== null;
                unset(Store::$entries["{$group}:{$key}"]);

                return $there;
            })
            : parent::delete($key, $group, $deprecated);
    }

    private static function ask(callable $question): mixed
    {
        try {
            return $question();
        } catch (RuntimeException) {
            return false;
        }
    }
}
