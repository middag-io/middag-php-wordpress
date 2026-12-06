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
 * The framework's session kit on a logged-in storage over the real user meta
 * of WordPress (WP-013, "Conformance").
 *
 * @internal
 */
#[CoversClass(WpSessionStorage::class)]
final class WpSessionStorageConformanceTest extends HostSessionStorageConformanceTestCase
{
    private SessionStorageFixture $fixture;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        SessionStorageFixture::createUsers(self::class);
    }

    public static function tearDownAfterClass(): void
    {
        SessionStorageFixture::deleteUsers();
        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        $this->fixture = new SessionStorageFixture();
        $this->fixture->signIn();
    }

    protected function tearDown(): void
    {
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
