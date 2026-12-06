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

use Middag\Framework\Http\Session\HostSessionOwnedException;
use Middag\WordPress\Http\Session\WpSessionStorage;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;

/**
 * The id belongs to WordPress: nothing of the framework may change it
 * (WP-013, "The storage").
 *
 * @internal
 */
#[CoversClass(WpSessionStorage::class)]
final class WpSessionOwnedIdTest extends SessionTestCase
{
    #[Test]
    public function regenerateThrows(): void
    {
        $this->visit();
        $this->signIn('alice');
        $storage = $this->storage();
        $session = $this->session($storage);
        $session->set('kept', 'yes');

        $id = $storage->getId();

        self::assertFalse($storage->supportsRegenerate());

        foreach ([false, true] as $destroy) {
            try {
                $storage->regenerate($destroy);
                self::fail('regenerate() throws');
            } catch (HostSessionOwnedException) {
                self::assertSame($id, $storage->getId());
                self::assertSame('yes', $session->get('kept'));
            }
        }
    }

    #[Test]
    public function setIdAndSetNameThrow(): void
    {
        $this->visit();
        $storage = $this->storage();
        $name = $storage->getName();

        foreach ([static fn () => $storage->setId('chosen-by-the-client'), static fn () => $storage->setName('PHPSESSID')] as $call) {
            try {
                $call();
                self::fail("The id and the name are not the application's.");
            } catch (HostSessionOwnedException) {
                self::assertSame($name, $storage->getName());
            }
        }
    }

    #[Test]
    public function invalidateAndMigrateThrowBeforeClearing(): void
    {
        $this->visit();
        $this->signIn('alice');
        $storage = $this->storage();
        $session = $this->session($storage);
        $session->set('kept', 'yes');
        $session->getFlashBag()->add('info', 'kept too');
        $id = $storage->getId();

        foreach ([static fn (): bool => $session->invalidate(), static fn (): bool => $session->migrate(true)] as $call) {
            try {
                $call();
                self::fail('invalidate() and migrate() throw.');
            } catch (HostSessionOwnedException) {
                self::assertSame('yes', $session->get('kept'));
                self::assertSame(['info' => ['kept too']], $session->getFlashBag()->peekAll());
                self::assertSame($id, $storage->getId());
            }
        }
    }
}
