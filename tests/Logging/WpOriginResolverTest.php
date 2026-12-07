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

use Middag\WordPress\Logging\WpOriginResolver;
use Middag\WordPress\Runtime\WpComponentContext;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * WP-009, rule 9: the origin of a log line, the first match of cli, task,
 * rest, ajax, cron, admin and web.
 *
 * @internal
 */
#[CoversClass(WpOriginResolver::class)]
final class WpOriginResolverTest extends TestCase
{
    protected function tearDown(): void
    {
        unset($GLOBALS['__wp_test_is_admin'], $GLOBALS['__wp_test_doing_ajax'], $GLOBALS['__wp_test_doing_cron'], $GLOBALS['__wp_test_current_action']);
    }

    #[Test]
    public function valuesByEntry(): void
    {
        $origin = new WpOriginResolver(new WpComponentContext('acme', '1.0.0'));
        self::assertSame('web', $origin->resolve());

        $GLOBALS['__wp_test_is_admin'] = true;
        self::assertSame('admin', $origin->resolve());

        $GLOBALS['__wp_test_doing_cron'] = true;
        self::assertSame('cron', $origin->resolve(), 'cron before admin');

        $GLOBALS['__wp_test_doing_ajax'] = true;
        self::assertSame('ajax', $origin->resolve(), 'ajax before cron');

        $GLOBALS['__wp_test_current_action'] = 'acme_messenger_envelope';
        self::assertSame('task', $origin->resolve(), 'a task of the component first of these');
    }

    #[Test]
    #[RunInSeparateProcess]
    public function aRestRequestIsRest(): void
    {
        \define('REST_REQUEST', true);
        $GLOBALS['__wp_test_is_admin'] = true;

        self::assertSame('rest', (new WpOriginResolver(new WpComponentContext('acme', '1.0.0')))->resolve());
    }

    #[Test]
    #[RunInSeparateProcess]
    public function wpCliComesFirst(): void
    {
        \define('WP_CLI', true);
        \define('REST_REQUEST', true);
        $GLOBALS['__wp_test_current_action'] = 'acme_messenger_envelope';

        self::assertSame('cli', (new WpOriginResolver(new WpComponentContext('acme', '1.0.0')))->resolve());
    }
}
