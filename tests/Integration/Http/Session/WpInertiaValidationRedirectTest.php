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

use Middag\Framework\Http\Session\FlashedErrors;
use Middag\Ui\Form\FormErrors;
use Middag\WordPress\Exception\WpSessionPayloadException;
use Middag\WordPress\Http\Session\WpSessionStorage;
use Middag\WordPress\Tests\Integration\Http\Session\Fixture\SessionFixtureKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;

/**
 * The Inertia validation errors survive the 303 of a failed form post and
 * are shown once (WP-013, "Flash and validation errors"), over real HTTP.
 *
 * @internal
 */
#[CoversClass(WpSessionStorage::class)]
final class WpInertiaValidationRedirectTest extends SessionHttpTestCase
{
    private const array ERRORS = ['name' => ['The name is required.']];

    #[Test]
    public function theErrorBagSurvivesTheSeeOtherRedirectLoggedIn(): void
    {
        $this->logInJar('alice');
        $before = array_keys($this->jar);

        $this->postTheForm();

        self::assertSame($before, array_keys($this->jar), 'a logged-in user needs no cookie of the library');
        self::assertSame(self::ERRORS, $this->shared()['errors']);
    }

    #[Test]
    public function theErrorBagSurvivesTheSeeOtherRedirectAnonymous(): void
    {
        $response = $this->postTheForm();

        self::assertNotNull($this->setCookie($response, '_middaglib_sid_' . WpSessionStorage::componentHash(SessionFixtureKernel::COMPONENT)), 'the cookie rides on the 303');
        self::assertSame(self::ERRORS, $this->shared()['errors']);
    }

    #[Test]
    public function theBagIsShownOnce(): void
    {
        $this->postTheForm();

        $page = $this->shared();
        self::assertSame(self::ERRORS, $page['errors']);
        self::assertSame(['error' => ['The form has errors.']], $page['flash']);

        $again = $this->shared();
        self::assertSame([], $again['errors']);
        self::assertSame([], $again['flash']);
    }

    #[Test]
    public function thePageSharesTheNonceAsCsrfToken(): void
    {
        $this->logInJar('alice');

        self::assertSame($this->nonce(), $this->shared()['csrfToken']);
        self::assertNotSame($this->nonce('other'), $this->shared()['csrfToken'], "the action is the product's");
    }

    #[Test]
    public function theErrorsCountTowardsThePayloadLimit(): void
    {
        $this->visit();
        $storage = $this->storage();
        $session = $this->session($storage);
        (new FlashedErrors($session))->flash(new FormErrors(['body' => [str_repeat('e', 9000)]]));

        $this->expectException(WpSessionPayloadException::class);
        $this->expectExceptionMessageMatches('/over the limit of 8192/');
        $storage->save();
    }

    /**
     * @return array{status: int, headers: array<string, list<string>>, cookies: array<string, string>, body: string}
     */
    private function postTheForm(): array
    {
        $response = $this->page('fixture', 'POST', '/form', ['name' => '', '_wpnonce' => $this->nonce()]);
        self::assertSame(303, $response['status'], $response['body']);

        return $response;
    }
}
