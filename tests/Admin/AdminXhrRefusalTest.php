<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Admin;

use Middag\WordPress\Admin\AdminRouteRegistrar;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use WpDieSignal;

/**
 * WP-008 rule 23: a refusal of the admin entry's gate is a typed error the
 * kernel's renderer answers (401 `unauthorized`, 403 `forbidden`), in JSON
 * for an XHR, and never `wp_die()` or `auth_redirect()`. WordPress's own
 * refusals stay before the entry runs: `wp-admin/admin.php` calls
 * `auth_redirect()` for a caller who is not logged in and the menu ends a
 * caller without the page's capability with `wp_die()` 403, both before
 * `admin_init`.
 *
 * @internal
 */
#[CoversClass(AdminRouteRegistrar::class)]
final class AdminXhrRefusalTest extends AdminEntryTestCase
{
    protected function tearDown(): void
    {
        unset($GLOBALS['__wp_test_auth_redirected']);
        parent::tearDown();
    }

    #[Test]
    public function anXhrRefusalIsATypedErrorAndNeverWpDie(): void
    {
        $xhr = ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest', 'HTTP_ACCEPT' => 'application/json'];

        // A viewer of the page, without the action's own capability.
        $this->grant('things.view');
        $forbidden = $this->refusal('/things/audit', $xhr);
        self::assertSame([403, 'forbidden'], $forbidden);

        // Nobody logged in.
        $GLOBALS['__wp_test_logged_in'] = false;
        $GLOBALS['__wp_test_user_id'] = 0;
        self::assertSame([401, 'unauthorized'], $this->refusal('/things', $xhr));

        self::assertArrayNotHasKey('__wp_test_auth_redirected', $GLOBALS);
        self::assertSame([], $this->answer('admin-fixture-things', '/things/audit')['ran']);
    }

    /**
     * The status and the envelope's error code of an admin request, failing
     * when the entry called `wp_die()`.
     *
     * @param array<string, string> $server
     *
     * @return array{0: null|int, 1: mixed}
     */
    private function refusal(string $route, array $server): array
    {
        try {
            $answer = $this->answer('admin-fixture-things', $route, 'GET', $server);
        } catch (WpDieSignal $wpDieSignal) {
            self::fail('The admin entry called wp_die(): ' . $wpDieSignal->getMessage());
        }

        self::assertTrue($answer['ended']);
        self::assertSame(['application/json'], array_map(static fn (string $type): string => explode(';', $type)[0], $answer['headers']['Content-Type'] ?? []));
        $body = json_decode($answer['body'], true);
        self::assertIsArray($body);

        return [$answer['status'], $body['error'] ?? null];
    }
}
