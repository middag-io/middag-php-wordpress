<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Http\Session;

use Middag\Framework\Http\Session\Conformance\HostSessionStorageConformanceTestCase;
use Middag\Framework\Http\Session\HostSessionStorage;
use Middag\WordPress\Http\Session\WpSessionStorage;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * The framework's session kit on an anonymous storage over the real
 * transients of WordPress (WP-013, "Conformance").
 *
 * @internal
 */
#[CoversClass(WpSessionStorage::class)]
final class WpAnonymousSessionStorageConformanceTest extends HostSessionStorageConformanceTestCase
{
    private SessionStorageFixture $fixture;

    protected function setUp(): void
    {
        $this->fixture = new SessionStorageFixture();
        $this->fixture->signOut();
    }

    protected function createStorage(): HostSessionStorage
    {
        return $this->fixture->storage();
    }

    protected function closeHostSession(HostSessionStorage $storage): void
    {
        $this->fixture->close();
    }

    protected function persistedAttribute(HostSessionStorage $storage, string $name): mixed
    {
        return $this->fixture->persistedAttribute($name);
    }
}
