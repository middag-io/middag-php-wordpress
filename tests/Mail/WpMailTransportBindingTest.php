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

use Middag\Framework\Kernel\FrameworkDefaults;
use Middag\Framework\Mail\Transport\AbstractHostTransport;
use Middag\WordPress\Mail\WpMailTransport;
use Middag\WordPress\Runtime\WpBootstrap;
use Middag\WordPress\Runtime\WpComponentContext;
use Middag\WordPress\Runtime\WpProductOptions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Mailer\Mailer;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mailer\Transport\TransportInterface;

/**
 * WP-012, item 4.
 *
 * @internal
 */
#[CoversClass(WpMailTransport::class)]
#[CoversClass(WpBootstrap::class)]
final class WpMailTransportBindingTest extends TestCase
{
    #[Test]
    public function isAHostTransportBoundUnderTheMailer(): void
    {
        $transport = new WpMailTransport();
        self::assertInstanceOf(AbstractHostTransport::class, $transport);
        self::assertSame('wordpress://wp_mail', (string) $transport);
        self::assertStringNotContainsString('@', (string) $transport);

        $builder = new ContainerBuilder();
        (new WpBootstrap(
            new WpComponentContext('acme', '1.0.0'),
            new WpProductOptions(pluginFile: __DIR__ . '/acme.php', componentName: 'acme', tablePrefix: 'acme_'),
        ))->configure($builder);
        FrameworkDefaults::register($builder, [], false);

        self::assertSame(WpMailTransport::class, $builder->getDefinition(TransportInterface::class)->getClass());
        $mailer = $builder->getDefinition(MailerInterface::class);
        self::assertSame(Mailer::class, $mailer->getClass());
        self::assertEquals(new Reference(TransportInterface::class), $mailer->getArgument(0));
    }
}
