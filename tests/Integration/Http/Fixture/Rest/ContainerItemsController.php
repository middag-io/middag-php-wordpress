<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Http\Fixture\Rest;

use Middag\Framework\Http\Attribute\Auth;
use Middag\WordPress\Http\Contract\RestControllerInterface;
use Middag\WordPress\Http\Controller\AbstractWpRestController;
use Middag\WordPress\Http\Routing\RestRoute;
use Middag\WordPress\Runtime\WpKernel;

/**
 * A REST controller on the REST base that reads its container, as a plugin's
 * controller does when it reaches a service of its own.
 *
 * @internal
 */
#[Auth(login: false)]
final class ContainerItemsController extends AbstractWpRestController implements RestControllerInterface
{
    public function routes(): array
    {
        return [new RestRoute('/container', 'GET', 'kernelClass')];
    }

    /**
     * @return array{kernel: string}
     */
    public function kernelClass(): array
    {
        return ['kernel' => $this->container()->get(WpKernel::class)::class];
    }
}
