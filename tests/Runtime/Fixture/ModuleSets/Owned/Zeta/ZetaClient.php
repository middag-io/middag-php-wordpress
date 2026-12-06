<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Runtime\Fixture\ModuleSets\Owned\Zeta;

/**
 * The service ZetaExtension defines as `zeta.client`.
 *
 * @internal
 */
final readonly class ZetaClient
{
    public function name(): string
    {
        return 'zeta';
    }
}
