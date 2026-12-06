<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Http\Session;

use Closure;
use LogicException;
use Middag\WordPress\Support\HookSupport;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;

/**
 * The WordPress actions that rotate a product's session, and its sweep
 * (WP-013). The base kernel registers them once per boot.
 *
 * | Action | The storage does |
 * |---|---|
 * | `wp_login` | expires the anonymous cookie, reading no request value |
 * | `set_logged_in_cookie` | the same, for a login that never calls `wp_signon()` |
 * | `wp_logout` | deletes the row of the session that ended; the token comes from `wp_get_session_token()`, the one sanctioned read of the logged-in cookie in a system callback |
 * | the sweep's hook | runs {@see WpSessionGarbageCollector::collect()} |
 *
 * The anonymous data is dropped at a login, never migrated: the anonymous id
 * may have been planted by another party.
 *
 * @api
 */
final readonly class WpSessionHooks
{
    /**
     * @param Closure(): WpSessionStorage    $storage   resolves the storage lazily, so a boot builds no storage
     * @param null|WpSessionGarbageCollector $collector the product's sweep
     */
    public function __construct(
        #[AutowireServiceClosure(WpSessionStorage::class)]
        private Closure $storage,
        private ?WpSessionGarbageCollector $collector = null,
    ) {}

    public function register(): void
    {
        HookSupport::addAction('wp_login', function (): void {
            $this->storage()->expireAnonymousCookie();
        }, 10, 0);
        HookSupport::addAction('set_logged_in_cookie', function (): void {
            $this->storage()->expireAnonymousCookie();
        }, 10, 0);
        HookSupport::addAction('wp_logout', function (mixed $userId = 0): void {
            // WordPress has destroyed the token and queued the expiring
            // cookies, but $_COOKIE still holds the old logged-in cookie.
            $this->storage()->destroyLoggedIn(\is_int($userId) ? $userId : (int) $userId, wp_get_session_token());
        }, 10, 1);

        if ($this->collector instanceof WpSessionGarbageCollector) {
            $collector = $this->collector;
            HookSupport::addAction($collector->hook(), static function () use ($collector): void {
                $collector->collect();
            }, 10, 0);
        }
    }

    private function storage(): WpSessionStorage
    {
        $storage = ($this->storage)();

        if (!$storage instanceof WpSessionStorage) {
            throw new LogicException(sprintf('The session storage closure must return a %s.', WpSessionStorage::class));
        }

        return $storage;
    }
}
