<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Logging;

use Middag\WordPress\Logging\WpActorResolver;
use Middag\WordPress\Runtime\WpComponentContext;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * WP-009, rule 8: the actor of a log line by entry kind, never a name.
 *
 * @internal
 */
#[CoversClass(WpActorResolver::class)]
final class WpActorResolverTest extends TestCase
{
    protected function tearDown(): void
    {
        unset($GLOBALS['__wp_test_user_id'], $GLOBALS['__wp_test_doing_cron'], $GLOBALS['__wp_test_current_action'], $GLOBALS['__wp_test_logged_in']);
    }

    #[Test]
    public function valuesByEntry(): void
    {
        $actor = new WpActorResolver(new WpComponentContext('acme', '1.0.0'));

        $GLOBALS['__wp_test_user_id'] = 0;
        self::assertSame('anonymous', $actor->resolve(), 'a visitor');

        $GLOBALS['__wp_test_user_id'] = 42;
        self::assertSame('user:42', $actor->resolve(), 'a logged-in user');

        $GLOBALS['__wp_test_current_action'] = 'acme_messenger_envelope';
        self::assertSame('system', $actor->resolve(), 'a task of the component, whoever is logged in');
        $GLOBALS['__wp_test_current_action'] = 'acme_recurring_prune';
        self::assertSame('system', $actor->resolve());
        $GLOBALS['__wp_test_current_action'] = 'other_messenger_envelope';
        self::assertSame('user:42', $actor->resolve(), "another component's task is not this one's");
        unset($GLOBALS['__wp_test_current_action']);

        $GLOBALS['__wp_test_user_id'] = 0;
        $GLOBALS['__wp_test_doing_cron'] = true;
        self::assertSame('system', $actor->resolve(), 'WP-Cron without a user');
    }

    #[Test]
    #[RunInSeparateProcess]
    public function wpCliWithoutAUserIsTheSystem(): void
    {
        \define('WP_CLI', true);
        $GLOBALS['__wp_test_user_id'] = 0;

        self::assertSame('system', (new WpActorResolver(new WpComponentContext('acme', '1.0.0')))->resolve());
    }

    #[Test]
    public function neverCarriesAName(): void
    {
        $GLOBALS['__wp_test_user_id'] = 7;
        $resolved = (new WpActorResolver(new WpComponentContext('acme', '1.0.0')))->resolve();

        self::assertMatchesRegularExpression('/^(user:\d+|system|anonymous)$/', $resolved, 'an id, never a login, an email or a display name');
        $source = (string) file_get_contents(\dirname(__DIR__, 2) . '/src/Logging/WpActorResolver.php');

        foreach (['user_login', 'user_email', 'display_name', 'wp_get_current_user', 'get_userdata'] as $needle) {
            self::assertStringNotContainsString($needle, $source);
        }
    }
}
