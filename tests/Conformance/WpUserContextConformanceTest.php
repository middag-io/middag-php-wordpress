<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Conformance;

use Middag\Framework\Bus\Conformance\UserContextResolverConformanceTestCase;
use Middag\Framework\Bus\Contract\UserContextResolverInterface;
use Middag\WordPress\Bus\WpUserContext;

/**
 * The framework's user context kit (FW-024) against the WordPress resolver:
 * WordPress user ids are integers, and a WP-Cron run is work no user asked
 * for, whoever WordPress has authenticated. The WP-CLI case is
 * {@see WpUserContextCliConformanceTest}.
 *
 * @internal
 */
final class WpUserContextConformanceTest extends UserContextResolverConformanceTestCase
{
    protected function tearDown(): void
    {
        unset($GLOBALS['__wp_test_user_id'], $GLOBALS['__wp_test_doing_cron']);
    }

    protected function createResolver(): UserContextResolverInterface
    {
        return new WpUserContext();
    }

    protected function actAsAnonymous(): void
    {
        $GLOBALS['__wp_test_user_id'] = 0;
    }

    protected function actAsUser(int|string $id): void
    {
        $GLOBALS['__wp_test_user_id'] = (int) $id;
    }

    protected function actAsSystemWork(): void
    {
        // The user stays authenticated in the process; WP-Cron runs.
        $GLOBALS['__wp_test_doing_cron'] = true;
    }

    protected function supportsStringIds(): bool
    {
        return false;
    }

    /**
     * WordPress has no "act as another user".
     */
    protected function supportsImpersonation(): bool
    {
        return false;
    }
}
