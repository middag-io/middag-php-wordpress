<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Mail;

use Middag\WordPress\Mail\WpMailTransport;
use Symfony\Component\Mime\Email;

/**
 * Resets the `wp_mail()` stub and the hook registry around each test.
 */
trait MailStubState
{
    protected function setUp(): void
    {
        $GLOBALS['__wp_test_mail'] = [];
        $GLOBALS['__wp_test_actions'] = [];
        unset($GLOBALS['__wp_test_mail_result'], $GLOBALS['__wp_test_mail_error'], $GLOBALS['wp_filter']);
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__wp_test_mail'], $GLOBALS['__wp_test_actions'], $GLOBALS['__wp_test_mail_result'], $GLOBALS['__wp_test_mail_error'], $GLOBALS['wp_filter']);
    }

    private function email(): Email
    {
        return (new Email())->from('Shop <shop@example.com>')->to('ada@example.com')->subject('Hi')->text('Plain body');
    }

    private function transport(): WpMailTransport
    {
        return new WpMailTransport();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function sent(): array
    {
        return $GLOBALS['__wp_test_mail'];
    }

    private function hooksLeft(string $hook): int
    {
        return \count($GLOBALS['__wp_test_actions'][$hook] ?? []);
    }
}
