<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Runtime\Fixture;

use Middag\Framework\Bus\Contract\UserContextResolverInterface;
use Middag\Framework\Http\Inertia\InertiaRequestListener;
use Middag\Framework\Observability\Contract\ErrorReporterInterface;
use Middag\WordPress\Http\Inertia\InertiaAdapter;

/**
 * An autowired service of the ports a product asks for by type: what the
 * compiled container hands it is what any product service gets.
 *
 * @internal
 */
final readonly class HostBindingsProbe
{
    public function __construct(
        public UserContextResolverInterface $userContext,
        public ErrorReporterInterface $errorReporter,
        public InertiaAdapter $inertia,
        public InertiaRequestListener $inertiaListener,
    ) {}
}
