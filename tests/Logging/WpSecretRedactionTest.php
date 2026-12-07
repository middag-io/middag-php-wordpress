<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Logging;

use Middag\Framework\Logging\Redactor\DefaultSecretRedactor;
use Middag\WordPress\Runtime\WpBootstrap;
use Middag\WordPress\Tests\Runtime\DumpTestCase;
use Middag\WordPress\Tests\Runtime\Fixture\DumpKernel;
use Middag\WordPress\Tests\Runtime\Fixture\StaticRecordingLogger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * WP-009 rule 7: the container's redactor adds the WordPress fragments to the
 * framework's, so a nonce, a cookie, a session token, a login cookie, a salt
 * and a password reach the inner logger redacted, nested arrays included.
 *
 * @internal
 */
#[CoversClass(WpBootstrap::class)]
final class WpSecretRedactionTest extends DumpTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        StaticRecordingLogger::reset();
        DumpKernel::$change = static function (ContainerBuilder $builder): void {
            $builder->register(WpBootstrap::INNER_LOGGER_ID, StaticRecordingLogger::class);
        };
        DumpKernel::init();
    }

    protected function tearDown(): void
    {
        DumpKernel::$change = null;
        StaticRecordingLogger::reset();
        parent::tearDown();
    }

    #[Test]
    public function wordpressKeysAreRedacted(): void
    {
        $logger = DumpKernel::get(LoggerInterface::class);
        self::assertInstanceOf(LoggerInterface::class, $logger);

        $logger->error('The request failed.', [
            '_wpnonce' => 'a1b2c3d4e5',
            'X-WP-Nonce' => 'f6e5d4c3b2',
            'Cookie' => 'wordpress_logged_in_0a1b=admin%7C1700000000',
            'Set-Cookie' => 'wp_middag_session=abc',
            'session_token' => 'tok3n',
            'wordpress_logged_in_0a1b2c' => 'admin|1700000000|tok3n|hmac',
            'wordpress_sec_0a1b2c' => 'admin|1700000000|tok3n|hmac',
            'AUTH_SALT' => 'pepper',
            'password' => 'hunter2',
            'LOGGED_IN_KEY' => 'k3y',
            'user_pass' => 'hunter2',
            'pass1' => 'hunter2',
            'pass2' => 'hunter2',
            'user_activation_key' => '1700000000:hash',
            'rp_key' => 'r3set',
            'wp-postpass_0123456789abcdef0123456789abcdef' => 'hash',
            'wordpress_0123456789abcdef0123456789abcdef' => 'admin|1700000000|tok3n|hmac',
            'wordpress_version' => '7.1.5',
            'request' => ['headers' => ['cookie' => 'nested', 'x-wp-nonce' => 'nested'], 'path' => '/wp-json/acme/v1/orders'],
            'order' => 42,
        ]);

        self::assertCount(1, StaticRecordingLogger::$records);
        $context = StaticRecordingLogger::$records[0]['context'];

        foreach (['_wpnonce', 'X-WP-Nonce', 'Cookie', 'Set-Cookie', 'session_token', 'wordpress_logged_in_0a1b2c', 'wordpress_sec_0a1b2c', 'AUTH_SALT', 'password', 'LOGGED_IN_KEY', 'user_pass', 'pass1', 'pass2', 'user_activation_key', 'rp_key', 'wp-postpass_0123456789abcdef0123456789abcdef', 'wordpress_0123456789abcdef0123456789abcdef'] as $key) {
            self::assertSame(DefaultSecretRedactor::REDACTED, $context[$key], $key);
        }

        self::assertIsArray($context['request']);
        self::assertSame(['cookie' => DefaultSecretRedactor::REDACTED, 'x-wp-nonce' => DefaultSecretRedactor::REDACTED], $context['request']['headers']);
        self::assertSame('/wp-json/acme/v1/orders', $context['request']['path'], 'a value that is no secret is kept');
        self::assertSame(42, $context['order']);
        self::assertSame('7.1.5', $context['wordpress_version'], 'the cookie rule is the exact hash shape, not every wordpress_ key');
    }

    #[Test]
    public function aSecretInTheMessageIsRedactedToo(): void
    {
        $logger = DumpKernel::get(LoggerInterface::class);
        self::assertInstanceOf(LoggerInterface::class, $logger);

        $logger->error('wp_insert_user failed: user_pass=hunter2 LOGGED_IN_KEY=zzz rp_key=r3set role=editor');

        $message = StaticRecordingLogger::$records[0]['message'];
        self::assertStringNotContainsString('hunter2', $message);
        self::assertStringNotContainsString('zzz', $message);
        self::assertStringNotContainsString('r3set', $message);
        self::assertStringContainsString('role=editor', $message);
    }

    #[Test]
    public function theAuthCookieIsRedactedWhenNested(): void
    {
        $logger = DumpKernel::get(LoggerInterface::class);
        self::assertInstanceOf(LoggerInterface::class, $logger);

        $logger->warning('Request.', ['request' => ['jar' => ['wordpress_0123456789ABCDEF0123456789ABCDEF' => 'admin|x']]]);

        self::assertSame(DefaultSecretRedactor::REDACTED, StaticRecordingLogger::$records[0]['context']['request']['jar']['wordpress_0123456789ABCDEF0123456789ABCDEF'] ?? null);
    }
}
