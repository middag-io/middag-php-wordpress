<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Conformance;

use Middag\Framework\Bus\Conformance\UserContextResolverConformanceTestCase;
use Middag\Framework\Bus\Contract\UserContextResolverInterface;
use Middag\WordPress\Bus\WpUserContext;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The framework's user context kit with WP-CLI as the work no user asked for:
 * `wp <command> --user=<id>` authenticates a user, and the resolver still
 * answers null. Each clause runs in its own process, because `WP_CLI` is a
 * constant.
 *
 * @internal
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class WpUserContextCliConformanceTest extends UserContextResolverConformanceTestCase
{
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
        // The user of `--user` stays authenticated; the process is WP-CLI.
        \define('WP_CLI', true);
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
