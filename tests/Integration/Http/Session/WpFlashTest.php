<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Http\Session;

use Middag\WordPress\Http\Session\WpSessionStorage;
use Middag\WordPress\Runtime\WpPluginOptions;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpFoundation\Session\Flash\AutoExpireFlashBag;
use Symfony\Component\HttpFoundation\Session\Flash\FlashBag;

/**
 * The Symfony FlashBag is the flash, and the `flash` prop is a list per
 * level (WP-013, "Flash and validation errors").
 *
 * @internal
 */
final class WpFlashTest extends SessionHttpTestCase
{
    #[Test]
    public function addAppends(): void
    {
        $this->visit();
        $storage = $this->storage();
        $session = $this->session($storage);
        $session->getFlashBag()->add('success', 'a');
        $session->getFlashBag()->add('success', 'b');
        $session->save();
        $cookie = $storage->pendingCookie();
        self::assertNotNull($cookie);

        $this->visit([$this->cookieName() => (string) $cookie->getValue()]);
        self::assertSame(['success' => ['a', 'b']], $this->session($this->storage())->getFlashBag()->all());
    }

    #[Test]
    public function allClears(): void
    {
        $this->signIn('alice');
        $this->visit();
        $session = $this->session($this->storage());
        $session->getFlashBag()->add('info', 'once');
        $session->save();

        $this->visit();
        $reader = $this->session($this->storage());
        self::assertSame(['info' => ['once']], $reader->getFlashBag()->all());
        $reader->save();

        $this->visit();
        self::assertSame([], $this->session($this->storage())->getFlashBag()->all(), 'all() read and cleared the messages, and the clear was saved.');
    }

    #[Test]
    public function autoExpireFlashBagIsAccepted(): void
    {
        $options = new WpPluginOptions(pluginFile: __FILE__, componentName: 'acme', tablePrefix: 'acme_', flashBag: AutoExpireFlashBag::class);
        self::assertSame(AutoExpireFlashBag::class, $options->flashBag);
        self::assertSame(FlashBag::class, (new WpPluginOptions(pluginFile: __FILE__, componentName: 'acme', tablePrefix: 'acme_'))->flashBag);

        $this->signIn('alice');

        // A message lives exactly the next request, read or not.
        foreach ([['add', []], ['shown', ['notice' => ['one request']]], ['gone', []]] as [$step, $expected]) {
            $this->visit();
            $session = $this->session($this->storage(), flashes: new AutoExpireFlashBag(WpSessionStorage::bagKey(self::COMPONENT, 'flashes')));
            $bag = $session->getFlashBag();

            if ($step === 'add') {
                $bag->add('notice', 'one request');
            }

            self::assertSame($expected, $bag->peekAll(), $step);
            $session->save();
        }
    }

    #[Test]
    public function controllerFlashWritesToTheRequestSession(): void
    {
        $this->logInJar('alice');
        $this->flashThrough('fixture', 'saved');

        self::assertSame(['saved'], $this->shared()['flash']['success'] ?? null);
    }

    #[Test]
    public function thePropIsAListPerLevel(): void
    {
        $this->flashThrough('fixture', 'first');

        self::assertSame(['success' => ['first']], $this->shared()['flash']);
        self::assertSame([], $this->shared()['flash'], 'the prop read the messages once');
    }

    #[Test]
    public function aResponseThatShowsNoPageLeavesTheMessages(): void
    {
        $this->logInJar('alice');
        $this->flashThrough('fixture', 'kept');

        // The 303 of a second post and a JSON answer show no page.
        $this->flashThrough('fixture', 'also kept');
        self::assertSame(200, $this->page('fixture', 'GET', '/json')['status']);

        self::assertSame(['success' => ['kept', 'also kept']], $this->shared()['flash']);
        self::assertSame([], $this->shared()['flash']);
    }

    /** The page of an old version: the browser loads it whole, and only then shows the messages. */
    #[Test]
    public function aFullVisitForANewVersionLeavesTheMessages(): void
    {
        $this->flashThrough('fixture', 'kept');

        $answer = $this->http('GET', '/session/fixture/page', headers: ['X-Inertia: true', 'X-Inertia-Version: of-yesterday']);
        self::assertSame(409, $answer['status']);
        self::assertArrayHasKey('x-inertia-location', $answer['headers']);

        self::assertSame(['success' => ['kept']], $this->shared()['flash']);
        self::assertSame([], $this->shared()['flash'], 'and once');
    }

    /** Whether the library answers an ordinary redirect with a 302 or with a 409 is of the framework. */
    #[Test]
    #[TestWith(['location', 409])]
    #[TestWith(['redirect', null])]
    public function aVisitToAnotherSiteLeavesTheMessages(string $how, ?int $status): void
    {
        $this->flashThrough('fixture', 'kept');

        $answer = $this->http('GET', '/session/fixture/away/' . $how, headers: ['X-Inertia: true']);
        self::assertContains($answer['status'], $status === null ? [302, 409] : [$status]);
        self::assertSame(['https://pay.example/checkout'], $answer['headers']['x-inertia-location'] ?? $answer['headers']['location'] ?? null);

        self::assertSame(['success' => ['kept', 'added on the way']], $this->shared()['flash']);
        self::assertSame([], $this->shared()['flash'], 'and once');
    }

    #[Test]
    public function twoAddsInConsecutiveRequestsArriveAsOneList(): void
    {
        // An anonymous visitor: the second request carries the cookie of the first.
        $this->flashThrough('fixture', 'a');
        $this->flashThrough('fixture', 'b');

        self::assertSame(['success' => ['a', 'b']], $this->shared()['flash']);

        // A logged-in user: the record is keyed by the WordPress session token.
        $this->jar = [];
        $this->logInJar('bob');
        $this->flashThrough('fixture', 'a');
        $this->flashThrough('fixture', 'b');

        self::assertSame(['success' => ['a', 'b']], $this->shared()['flash']);
    }
}
