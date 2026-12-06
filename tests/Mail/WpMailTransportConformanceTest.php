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

use Middag\Framework\Mail\Conformance\MailTransportConformanceTestCase;
use Middag\WordPress\Mail\WpMailTransport;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\Mailer\Transport\TransportInterface;

/**
 * WP-012, item 13: the framework's mail transport kit.
 *
 * @internal
 */
#[CoversClass(WpMailTransport::class)]
final class WpMailTransportConformanceTest extends MailTransportConformanceTestCase
{
    use MailStubState;

    protected function createTransport(): TransportInterface
    {
        return new WpMailTransport();
    }

    protected function delivered(): array
    {
        return $GLOBALS['__wp_test_mail'];
    }

    protected function acceptedRecipients(): array
    {
        return ['ada@example.com'];
    }
}
