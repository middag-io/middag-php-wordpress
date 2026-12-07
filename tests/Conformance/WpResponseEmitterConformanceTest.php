<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Conformance;

use Middag\Framework\Http\Conformance\ResponseEmitterConformanceTestCase;
use Middag\WordPress\Http\WpResponseEmitter;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * The framework's emitter kit (FW-024) over a child web server: the replace
 * policy, the status, streaming bodies, no end of the request, and a body
 * after headers already left. The kit methods run inherited.
 *
 * @internal
 */
#[CoversClass(WpResponseEmitter::class)]
final class WpResponseEmitterConformanceTest extends ResponseEmitterConformanceTestCase
{
    protected function hostBootstrapFile(): string
    {
        return __DIR__ . '/Fixture/emitter-host.php';
    }

    protected function emitterExpression(): string
    {
        return 'new \\' . WpResponseEmitter::class . '(new \Psr\Log\NullLogger())';
    }
}
