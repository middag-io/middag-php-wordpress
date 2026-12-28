<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Http;

use Middag\Framework\Observability\RequestId;

/**
 * The id of the web request that WordPress serves, for what answers outside the
 * kernel of the framework: a refusal of the REST API, and a callback that the
 * plugin registers by itself. It is one for the whole request, whatever plugin
 * asks, and the kernel keeps it ({@see WpRequestIdListener}), so the answer and
 * the log say the same.
 *
 * @internal
 */
final class WpRequestId
{
    private static ?string $id = null;

    public static function current(): string
    {
        return self::$id ??= RequestId::generate();
    }

    /**
     * The service of the container. It begins with this id in a web request, and
     * with none in WP-Cron and in a command, where each message brings its own.
     */
    public static function service(): RequestId
    {
        $requestId = new RequestId();

        if (self::ofAWebRequest()) {
            $requestId->set(self::current());
        }

        return $requestId;
    }

    /**
     * Whether somebody's browser or program is waiting for the answer.
     */
    public static function ofAWebRequest(): bool
    {
        return isset($_SERVER['REQUEST_METHOD']) && !wp_doing_cron() && (!\defined('WP_CLI') || \constant('WP_CLI') !== true);
    }

    /**
     * Forget the id, for a test that serves more than one request.
     */
    public static function reset(): void
    {
        self::$id = null;
    }
}
