<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Http\Routing;

use Middag\WordPress\Http\Routing\PublicRouteRegistrar;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;

/**
 * WP-001 rule 4: a page response is returned to the kernel, never emitted by
 * the controller, so it passes the `kernel.response` listeners: the framework's
 * Inertia listener makes it vary on `X-Inertia`, and the emitted response
 * carries that header.
 *
 * @internal
 */
#[CoversClass(PublicRouteRegistrar::class)]
final class PageResponseListenersTest extends FrontEntryTestCase
{
    #[Test]
    public function aPageResponseCarriesVaryXInertia(): void
    {
        $this->boot();
        $this->request('/hello');

        $this->templateRedirect();

        self::assertSame(200, $this->emitter()->status);
        self::assertStringContainsString('X-Inertia', implode(', ', $this->emitter()->headers['Vary'] ?? []));
        self::assertSame(['hello'], $this->emitter()->headers['X-Front'] ?? null, "the controller's own headers stay");
    }
}
