<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Admin;

use Middag\WordPress\Tests\Runtime\Fixture\Admin\ThingsController;
use PHPUnit\Framework\Attributes\Test;

/**
 * WP-008, rule 4: login and capability are decided before the arguments of
 * the action are resolved, so an anonymous XHR with a body the payload
 * mapper would refuse gets 401, never 422.
 *
 * @internal
 */
final class AdminPayloadAccessTest extends AdminEntryTestCase
{
    private const array XHR = ['CONTENT_TYPE' => 'application/x-www-form-urlencoded', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest', 'HTTP_ORIGIN' => 'https://example.test'];

    #[Test]
    public function anAnonymousXhrWithAnInvalidBodyGets401Never422(): void
    {
        $GLOBALS['__wp_test_logged_in'] = false;
        $GLOBALS['__wp_test_user_id'] = 0;

        foreach ([[], ['name' => ''], ['name' => ['nested']]] as $body) {
            $this->reboot();
            $this->request('admin.php', ['page' => 'admin-fixture-things', 'route' => '/things/create'], 'POST', $body, self::XHR);
            $this->adminInit();

            self::assertSame(401, $this->emitter()->status);
            self::assertSame('unauthorized', json_decode($this->emitter()->body, true)['error'] ?? null);
        }

        self::assertSame([], ThingsController::$ran);

        // The same body from a user who passes the gate reaches the mapper.
        $GLOBALS['__wp_test_logged_in'] = true;
        $GLOBALS['__wp_test_user_id'] = 7;
        $this->grant('things.view');
        $this->reboot();
        $this->request('admin.php', ['page' => 'admin-fixture-things', 'route' => '/things/create'], 'POST', ['name' => '', '_wpnonce' => $this->nonce()], self::XHR);
        $this->adminInit();

        self::assertSame(422, $this->emitter()->status);
    }

    /**
     * PHP gives no field of a form over `post_max_size`, the token included: the
     * answer names the size, and not the token.
     */
    #[Test]
    public function aFormOverTheLimitOfPhpSaysItAndNotThatTheTokenIsMissing(): void
    {
        $this->grant('things.view');
        $limit = ini_parse_quantity((string) \ini_get('post_max_size'));
        self::assertGreaterThan(0, $limit);

        foreach ([[$limit + 1, 413], [$limit, 403]] as [$length, $status]) {
            $this->reboot();
            $this->request('admin.php', ['page' => 'admin-fixture-things', 'route' => '/things/create'], 'POST', [], ['HTTP_ORIGIN' => 'https://example.test', 'CONTENT_TYPE' => 'application/x-www-form-urlencoded', 'CONTENT_LENGTH' => (string) $length] + self::XHR);
            $this->adminInit();

            self::assertSame($status, $this->emitter()->status);
            self::assertSame([], ThingsController::$ran);
        }

        unset($_SERVER['CONTENT_LENGTH']);
    }
}
