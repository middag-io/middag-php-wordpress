<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Runtime\Fixture\Front;

use Middag\Framework\Http\Attribute\Auth;
use Middag\Framework\Http\Controller\AbstractApiController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\AsController;

/**
 * A plugin's API controller that answers its own 5xx through the framework's
 * `errorResponse()`, passing a detail meant for debugging only.
 *
 * @internal
 */
#[AsController]
final class ApiErrorController extends AbstractApiController
{
    public const string DETAIL = 'SQLSTATE[HY000] at /srv/plugins/acme/src/Store.php:42';

    #[Auth(login: false)]
    public function failing(): JsonResponse
    {
        return $this->errorResponse('The order store failed.', 500, ['detail' => self::DETAIL]);
    }
}
