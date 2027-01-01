<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Http;

use Middag\Framework\Http\EventListener\RefusedFormListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * A form that PHP refused for its size arrives with no field, the token
 * included. The entries of WordPress ask for the token before the kernel runs,
 * so they ask here, with the framework's own listener, before they say that the
 * token is missing.
 *
 * @internal
 */
final class RefusedForm
{
    private function __construct() {}

    /**
     * The 413 that the kernel answers to this request, or null.
     */
    public static function of(Request $request): ?HttpException
    {
        $kernel = new class implements HttpKernelInterface {
            public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = true): never
            {
                throw new HttpException(500, 'It answers no request.');
            }
        };

        try {
            (new RefusedFormListener())->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        } catch (HttpException $httpException) {
            return $httpException;
        }

        return null;
    }
}
