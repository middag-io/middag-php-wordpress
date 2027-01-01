<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Http\Session\Fixture;

use WP_Object_Cache;

/**
 * A persistent object cache whose server is a directory, so every process sees
 * the same entries, and the server can stop and come back. While it is stopped
 * it finds nothing and takes nothing. Only the transients go to it.
 */
final class ObjectCacheInFiles extends WP_Object_Cache
{
    /** How many of the next writes the server refuses although it answers. */
    public int $refuses = 0;

    private function __construct(private readonly string $server)
    {
        parent::__construct();
    }

    public static function start(string $server): self
    {
        $GLOBALS['wp_object_cache'] = $cache = new self($server);
        wp_using_ext_object_cache(true);

        return $cache;
    }

    public static function end(): void
    {
        $GLOBALS['wp_object_cache'] = new WP_Object_Cache();
        wp_using_ext_object_cache(false);
    }

    public function stop(): void
    {
        touch($this->server . '/stopped');
    }

    public function comeBack(): void
    {
        unlink($this->server . '/stopped');
    }

    public function set($key, $data, $group = 'default', $expire = 0)
    {
        if ($group !== 'transient') {
            return parent::set($key, $data, $group, $expire);
        }

        if ($this->isStopped() || $this->refuses-- > 0) {
            return false;
        }

        return file_put_contents($this->file($key), serialize([$data, $expire > 0 ? time() + $expire : PHP_INT_MAX])) !== false;
    }

    public function get($key, $group = 'default', $force = false, &$found = null)
    {
        if ($group !== 'transient') {
            return parent::get($key, $group, $force, $found);
        }

        $found = false;

        if ($this->isStopped() || !is_file($this->file($key))) {
            return false;
        }

        [$data, $until] = unserialize((string) file_get_contents($this->file($key)), ['allowed_classes' => false]);
        $found = $until > time();

        return $found ? $data : false;
    }

    public function delete($key, $group = 'default', $deprecated = false)
    {
        if ($group !== 'transient') {
            return parent::delete($key, $group, $deprecated);
        }

        return !$this->isStopped() && is_file($this->file($key)) && unlink($this->file($key));
    }

    private function isStopped(): bool
    {
        clearstatcache();

        return is_file($this->server . '/stopped');
    }

    private function file(int|string $key): string
    {
        return $this->server . '/' . hash('sha256', (string) $key);
    }
}
