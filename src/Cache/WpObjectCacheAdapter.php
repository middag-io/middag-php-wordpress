<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Cache;

use Middag\WordPress\Database\WpDatabaseError;
use Middag\WordPress\Exception\WordPressAdapterException;
use Middag\WordPress\Exception\WordPressDatabaseException;
use Middag\WordPress\Support\GlobalsSupport;
use Symfony\Component\Cache\Adapter\AbstractAdapter;
use Symfony\Component\Cache\CacheItem;
use Symfony\Component\Cache\Marshaller\DefaultMarshaller;
use Throwable;
use wpdb;

/**
 * PSR-6 cache pool over the WordPress object cache or, without a persistent
 * object cache, over transients.
 *
 * The backend is chosen once, at the first operation, by
 * `wp_using_ext_object_cache()`: with a persistent drop-in the pool uses
 * `wp_cache_get()`, `wp_cache_set()` and `wp_cache_delete()` in the group;
 * without one it uses `get_transient()`, `set_transient()` and
 * `delete_transient()` under the name `<group>_<id>`. The plain object cache
 * lives for one request, so it is never used without a drop-in, and the pool
 * never falls back to memory.
 *
 * `clear()` bumps a namespace version, so entries of the old version are never
 * read again and go when they expire; it lists no key and never flushes a group or the whole object cache, which would
 * clear other namespaces or other plugins. The TTL is per item. A stored
 * `false` is a hit: values are wrapped in a one-element array. On the
 * transient backend the value inside the array is marshalled by Symfony's
 * `DefaultMarshaller` and base64-encoded, because a transient is a row of
 * the text options table: the metadata Symfony keeps with an item holds
 * bytes that are not UTF-8, which wpdb strips, and the row would no longer
 * unserialize.
 *
 * Public surface: the constructor takes the cache group (`[a-z0-9_]{1,40}`),
 * an optional namespace and default lifetime.
 *
 * @api
 */
final class WpObjectCacheAdapter extends AbstractAdapter
{
    private const string GROUP_PATTERN = '/^[a-z0-9_]{1,40}$/D';

    /** Longest transient name WordPress stores (the option name column is 191, minus `_transient_timeout_`). */
    private const int TRANSIENT_NAME_LIMIT = 172;

    /** Longest key a Memcached-backed object cache accepts. */
    private const int OBJECT_CACHE_KEY_LIMIT = 250;

    /**
     * Bytes left for what a Memcached drop-in puts before the group in its
     * key (`<WP_CACHE_KEY_SALT><blog id>:`): a salt of up to 52 bytes and
     * the largest blog id.
     */
    private const int OBJECT_CACHE_KEY_RESERVE = 64;

    /** What is written to know whether the server answers. No id of the pool begins like it. */
    private const string PROBE = '~answers';

    private const int PROBE_LIFETIME = 60;

    /** `null` until the first operation reads `wp_using_ext_object_cache()`. */
    private ?bool $persistent = null;

    /** Whether the server took an entry in this request: a reading that finds nothing does not ask again. */
    private bool $answered = false;

    /** Why the database did not write a transient, since the last clearing began. */
    private ?Throwable $refusal = null;

    /** Whether it did not because it does not answer, or takes no write at all. */
    private bool $databaseIsDown = false;

    private readonly DefaultMarshaller $marshaller;

    /**
     * @param string $group                     cache group, `[a-z0-9_]{1,40}`
     * @param string $namespace                 pool namespace inside the group
     * @param int    $defaultLifetime           default TTL in seconds, 0 for none
     * @param int    $noExpiryTransientLifetime TTL written for a no-expiry item on the transient backend, so
     *                                          that WordPress does not autoload its row
     *
     * @throws WordPressAdapterException when the group is empty or malformed
     */
    public function __construct(
        private readonly string $group,
        string $namespace = '',
        int $defaultLifetime = 0,
        private readonly int $noExpiryTransientLifetime = 2592000,
    ) {
        if (preg_match(self::GROUP_PATTERN, $group) !== 1) {
            throw new WordPressAdapterException(sprintf(
                'Cache group "%s" is invalid: it must match [a-z0-9_]{1,40}.',
                $group,
            ));
        }

        $this->marshaller = new DefaultMarshaller();
        parent::__construct($namespace, $defaultLifetime);
        $this->enableVersioning();
    }

    /**
     * With the server off, the pool of Symfony reads the version first and lets
     * that failure out. A clear that was not made is an answer here.
     */
    public function clear(string $prefix = ''): bool
    {
        $this->forgetTheRefusal();

        try {
            $cleared = parent::clear($prefix);

            return !$this->wasRefused('Failed to clear the cache') && $cleared;
        } catch (WordPressAdapterException $exception) {
            CacheItem::log($this->logger, 'Failed to clear the cache: ' . $exception->getMessage(), ['exception' => $exception, 'cache-adapter' => self::class]);

            return false;
        }
    }

    /**
     * False when the database kept one of them: its old value is still read, here
     * and in the other processes, until it expires or is cleared again.
     */
    public function deleteItems(array $keys): bool
    {
        $this->forgetTheRefusal();
        $deleted = parent::deleteItems($keys);

        return !$this->wasRefused('Failed to delete from the cache') && $deleted;
    }

    protected function doFetch(array $ids): iterable
    {
        $values = [];

        foreach ($ids as $id) {
            $id = (string) $id;
            $stored = $this->read($id);

            if (is_array($stored) && array_key_exists(0, $stored)) {
                $values[$id] = $stored[0];
            }
        }

        return $values;
    }

    protected function doHave(string $id): bool
    {
        $stored = $this->read($id);

        return is_array($stored) && array_key_exists(0, $stored);
    }

    protected function doDelete(array $ids): bool
    {
        $persistent = $this->usesObjectCache();

        foreach ($ids as $id) {
            $id = (string) $id;

            if ($persistent) {
                // False says "it was not there" and "the server did not answer".
                if (!wp_cache_delete($id, $this->group)) {
                    $this->assertAnswers();
                }
            } else {
                // An exception here would make Symfony send each one again, and wait again for a row that is locked.
                if (!delete_transient($this->transientName($id))) {
                    $this->keepTheRefusal();
                }

                // Each of the others would wait for the connection again.
                if ($this->databaseIsDown) {
                    break;
                }
            }
        }

        return true;
    }

    /**
     * Symfony changed the version of the namespace before this call, so no entry
     * of the old one is read again. They go when they expire: a transient by the
     * daily task of WordPress.
     */
    protected function doClear(string $namespace): bool
    {
        if ($this->usesObjectCache()) {
            // A server that is off did not take the new version.
            $this->assertAnswers();
        }

        return true;
    }

    protected function doSave(array $values, int $lifetime): array|bool
    {
        $persistent = $this->usesObjectCache();
        $failed = [];

        foreach ($values as $id => $value) {
            $id = (string) $id;

            if ($persistent) {
                $saved = wp_cache_set($id, [$value], $this->group, $lifetime);
                $this->answered = $saved;
            } else {
                $wrapped = $this->encode($value);

                if ($wrapped === null) {
                    $failed[] = $id;

                    continue;
                }

                $name = $this->transientName($id);
                // A lifetime of 0 would make set_transient() autoload the row.
                $saved = set_transient($name, $wrapped, $lifetime > 0 ? $lifetime : $this->noExpiryTransientLifetime);

                if (!$saved) {
                    $this->keepTheRefusal();
                }

                // update_option() answers false when the value is unchanged.
                if (!$saved && get_transient($name) === $wrapped) {
                    $saved = true;
                }
            }

            if (!$saved) {
                $failed[] = $id;
            }
        }

        return $failed === [] ? true : $failed;
    }

    /**
     * Resolve the backend before the parent builds an id, because the id length
     * limit depends on it.
     */
    protected function getId(mixed $key, ?string $namespace = null): string
    {
        // The drop-in key is '<salt><blog id>:<group>:<id>'; the transient name is '<group>_<id>'.
        $this->maxIdLength = $this->usesObjectCache()
            ? self::OBJECT_CACHE_KEY_LIMIT - self::OBJECT_CACHE_KEY_RESERVE - strlen($this->group) - 1
            : self::TRANSIENT_NAME_LIMIT - strlen($this->group) - 1;

        return parent::getId($key, $namespace);
    }

    /**
     * Says to the log why the database did not clear. With an exception, the guard of
     * the framework pauses the whole pool, which is right for a database that does not
     * answer or takes no write at all. Any other one refused this entry alone, so its cause has another name:
     * the guard goes on with the others, and tries this one again.
     */
    private function wasRefused(string $what): bool
    {
        if (!$this->refusal instanceof Throwable) {
            return false;
        }

        CacheItem::log($this->logger, $what . ': ' . $this->refusal->getMessage(), [$this->databaseIsDown ? 'exception' : 'cause' => $this->refusal, 'cache-adapter' => self::class]);

        return true;
    }

    /**
     * WordPress answers false for a transient that is not there, for a value that is
     * the same, and for a statement that failed. `$wpdb` empties its error before
     * each statement, so what is there now is of the last one. While WordPress is
     * installed, a transient never reaches the database.
     */
    private function keepTheRefusal(): void
    {
        $wpdb = GlobalsSupport::wpdb();

        if (!$wpdb instanceof wpdb || wp_installing()) {
            return;
        }

        if (!$this->databaseIsDown && WpDatabaseError::isDown($wpdb)) {
            $this->databaseIsDown = true;
            $this->refusal = WpDatabaseError::cause($wpdb) ?? new WordPressDatabaseException('The connection to the database was lost.');
        }

        $this->refusal ??= WpDatabaseError::cause($wpdb);
    }

    private function forgetTheRefusal(): void
    {
        $this->refusal = null;
        $this->databaseIsDown = false;
    }

    private function usesObjectCache(): bool
    {
        // WordPress answers null, not false, when no drop-in was ever loaded.
        return $this->persistent ??= wp_using_ext_object_cache() === true;
    }

    /**
     * WordPress gives one answer to "it is not there" and to "the server is
     * off". A server that takes no entry is off, and the pool says it with an
     * exception, as the pools of Symfony do, so whoever guards it stops asking
     * for a while and clears later what was not cleared now.
     *
     * A clear always asks. A reading asks until the server answered once in this
     * request: after that, an entry that is not there is computed, which is right
     * either way, and saving it tells when the server is off.
     *
     * A drop-in that keeps the entries in the memory of the request when its
     * server is off takes this one too, and nothing tells that it is off.
     *
     * @throws WordPressAdapterException when the server took nothing
     */
    private function assertAnswers(): void
    {
        $this->answered = wp_cache_set(self::PROBE, 1, $this->group, self::PROBE_LIFETIME);

        if (!$this->answered) {
            throw new WordPressAdapterException('The object cache does not answer.');
        }
    }

    /**
     * WordPress remembers, until the request ends, that an option was not there.
     * Whoever waited for another request to fill the entry looks again, and has
     * to find it.
     */
    private function forgetThatItWasMissing(string $id): void
    {
        $missing = wp_cache_get('notoptions', 'options');
        $name = $this->transientName($id);

        if (\is_array($missing) && (isset($missing['_transient_' . $name]) || isset($missing['_transient_timeout_' . $name]))) {
            unset($missing['_transient_' . $name], $missing['_transient_timeout_' . $name]);
            wp_cache_set('notoptions', $missing, 'options');
        }
    }

    private function read(string $id): mixed
    {
        if ($this->usesObjectCache()) {
            $found = false;
            $stored = wp_cache_get($id, $this->group, false, $found);

            if (!$found && !$this->answered) {
                $this->assertAnswers();
            }

            return $found ? $stored : false;
        }

        $value = $this->decode(get_transient($this->transientName($id)));

        if ($value === false) {
            $this->forgetThatItWasMissing($id);
        }

        return $value;
    }

    /**
     * The transient form of a value: a one-element array holding the
     * base64 of its marshalled form, or null when it cannot be marshalled.
     *
     * @return null|array{string}
     */
    private function encode(mixed $value): ?array
    {
        $failed = [];
        $marshalled = $this->marshaller->marshall(['v' => $value], $failed);

        return isset($marshalled['v']) && $failed === [] ? [base64_encode($marshalled['v'])] : null;
    }

    /**
     * The value of a transient form, as `[value]`, or false for a miss or a
     * row that does not decode.
     *
     * @return array{mixed}|false
     */
    private function decode(mixed $stored): array|false
    {
        if (!\is_array($stored) || !\is_string($stored[0] ?? null)) {
            return false;
        }

        $marshalled = base64_decode($stored[0], true);

        if ($marshalled === false) {
            return false;
        }

        try {
            return [$this->marshaller->unmarshall($marshalled)];
        } catch (Throwable) {
            return false;
        }
    }

    private function transientName(string $id): string
    {
        return $this->group . '_' . $id;
    }
}
