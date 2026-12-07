<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Logging;

use Middag\Framework\Logging\Contract\SecretRedactorInterface;
use Middag\Framework\Logging\Redactor\DefaultSecretRedactor;

/**
 * The container's redactor (WP-009, rule 7): the framework's redactor with the
 * WordPress key fragments, plus WordPress's authentication cookie of a site
 * without SSL, `wordpress_<COOKIEHASH>`, whose name is the fixed prefix and
 * the 32 hex characters of the site hash. A fragment `wordpress_` would be too
 * wide, so the cookie is matched by its exact shape, nested arrays included.
 *
 * @internal
 */
final readonly class WpSecretRedactor implements SecretRedactorInterface
{
    /** WordPress's `AUTH_COOKIE` name on a site without SSL: `wordpress_` and `md5(siteurl)`. */
    private const string AUTH_COOKIE = '/^wordpress_[0-9a-f]{32}$/iD';

    public function __construct(private DefaultSecretRedactor $redactor) {}

    public function redact(array $context): array
    {
        return $this->redactCookies($this->redactor->redact($context));
    }

    /**
     * @param array<array-key, mixed> $context
     *
     * @return array<array-key, mixed>
     */
    private function redactCookies(array $context): array
    {
        foreach ($context as $key => $value) {
            if (\is_string($key) && preg_match(self::AUTH_COOKIE, $key) === 1) {
                $context[$key] = DefaultSecretRedactor::REDACTED;
            } elseif (\is_array($value)) {
                $context[$key] = $this->redactCookies($value);
            }
        }

        return $context;
    }
}
