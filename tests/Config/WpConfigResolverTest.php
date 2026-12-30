<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Config;

use Middag\Framework\Kernel\ConfigOrigin;
use Middag\Framework\Kernel\Enum\ConfigSource;
use Middag\WordPress\Config\WpConfigResolver;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
final class WpConfigResolverTest extends TestCase
{
    /** @var array<int, string> env var names set by the test, cleared in tearDown */
    private array $envVars = [];

    protected function setUp(): void
    {
        $GLOBALS['__wp_test_options'] = [];
    }

    protected function tearDown(): void
    {
        foreach ($this->envVars as $name) {
            putenv($name);
        }
        $this->envVars = [];
        unset($GLOBALS['__wp_test_options'], $GLOBALS['__wp_test_transients'], $GLOBALS['__wp_test_transient_expiry']);
    }

    #[Test]
    public function envVarWinsOverOptionAndDefault(): void
    {
        $this->setEnv('MIDDAGLIB_SMTP_HOST', 'env.example.test');
        $GLOBALS['__wp_test_options']['middaglib_smtp_host'] = 'option.example.test';

        $resolver = new WpConfigResolver();

        self::assertSame('env.example.test', $resolver->get('smtp_host', null, 'default.example.test'));
    }

    #[Test]
    public function optionIsUsedWhenNoEnvVarExists(): void
    {
        $GLOBALS['__wp_test_options']['middaglib_smtp_host'] = 'option.example.test';

        $resolver = new WpConfigResolver();

        self::assertSame('option.example.test', $resolver->get('smtp_host'));
    }

    #[Test]
    public function defaultIsReturnedWhenNothingResolves(): void
    {
        $resolver = new WpConfigResolver();

        self::assertSame('fallback', $resolver->get('missing_key', null, 'fallback'));
        self::assertSame('', $resolver->get('missing_key'));
    }

    #[Test]
    public function perEntityKeyWinsOverTheGlobalKey(): void
    {
        $this->setEnv('MIDDAGLIB_PROVIDER_KEY', 'global-secret');
        $this->setEnv('MIDDAGLIB_PROVIDER_KEY_ACME', 'acme-secret');

        $resolver = new WpConfigResolver();

        self::assertSame('acme-secret', $resolver->get('provider_key', 'acme'));
    }

    #[Test]
    public function globalKeyIsTheFallbackForAnUnknownEntitySlug(): void
    {
        $this->setEnv('MIDDAGLIB_PROVIDER_KEY', 'global-secret');

        $resolver = new WpConfigResolver();

        self::assertSame('global-secret', $resolver->get('provider_key', 'unknown'));
    }

    #[Test]
    public function customPrefixesAreHonoured(): void
    {
        $this->setEnv('ACME_API_TOKEN', 'env-token');
        $GLOBALS['__wp_test_options']['acme_api_url'] = 'https://api.acme.test';

        $resolver = new WpConfigResolver('ACME_', 'acme_');

        self::assertSame('env-token', $resolver->get('api_token'));
        self::assertSame('https://api.acme.test', $resolver->get('api_url'));
    }

    #[Test]
    public function hasReflectsResolvability(): void
    {
        $this->setEnv('MIDDAGLIB_PRESENT', 'yes');

        $resolver = new WpConfigResolver();

        self::assertTrue($resolver->has('present'));
        self::assertFalse($resolver->has('absent'));
    }

    #[Test]
    public function aBlankValueGoesToTheNextSourceUnlessTheSettingAcceptsIt(): void
    {
        $resolver = new WpConfigResolver('ACME_', 'acme_');
        $this->setEnv('ACME_SENDER', '');
        self::assertSame('fallback', $resolver->get('sender', null, 'fallback'));
        self::assertSame('', $resolver->get('sender', null, 'fallback', true));

        $GLOBALS['__wp_test_options']['acme_sender'] = 'saved';
        self::assertSame('saved', $resolver->get('sender', null, 'fallback'));
        self::assertSame('', $resolver->get('sender', null, 'fallback', true), 'the blank variable is the answer of who accepts a blank');

        $GLOBALS['__wp_test_options']['acme_sender_br'] = '';
        self::assertSame('saved', $resolver->get('sender', 'br', 'fallback'));
        self::assertSame('', $resolver->get('sender', 'br', 'fallback', true));
        self::assertSame('fallback', $resolver->get('missing', null, 'fallback', true), 'nothing saved is not a blank');
    }

    #[Test]
    public function originNamesTheSourceThatAnsweredAndTheOnesThatLost(): void
    {
        $resolver = new WpConfigResolver('ACME_', 'acme_');
        self::assertEquals(new ConfigOrigin(ConfigSource::Default), $resolver->origin('token'));

        $GLOBALS['__wp_test_options']['acme_token'] = 'saved';
        self::assertEquals(new ConfigOrigin(ConfigSource::Screen, 'acme_token'), $resolver->origin('token'));

        $this->setEnv('ACME_TOKEN', 'forced');
        self::assertEquals(new ConfigOrigin(ConfigSource::Environment, 'ACME_TOKEN', [ConfigSource::Screen]), $resolver->origin('token'));

        $GLOBALS['__wp_test_options']['acme_token_br'] = 'of br';
        self::assertEquals(new ConfigOrigin(ConfigSource::Screen, 'acme_token_br', [ConfigSource::Environment]), $resolver->origin('token', 'br'));
        self::assertEquals(new ConfigOrigin(ConfigSource::Environment, 'ACME_TOKEN', [ConfigSource::Screen]), $resolver->origin('token', 'pt'));

        $this->setEnv('ACME_TOKEN', '');
        self::assertEquals(new ConfigOrigin(ConfigSource::Screen, 'acme_token'), $resolver->origin('token'), 'a blank value answers for nothing');
        self::assertStringNotContainsString('saved', var_export($resolver->origin('token'), true));
    }

    #[Test]
    public function aComponentReadsItsOwnNamesAndThenTheSharedOnesAndSaysSo(): void
    {
        $GLOBALS['__wp_test_options'] = ['middaglib_token' => 'secret of before', 'middaglib_token_br' => 'of br', 'middaglib_sender' => 'plain-old'];
        $resolver = WpConfigResolver::forComponent('acme-shop');

        $log = $this->logOf(static function () use ($resolver): void {
            self::assertSame('secret of before', $resolver->get('token'));
            self::assertSame('secret of before', $resolver->get('token'));
        });
        self::assertSame(1, substr_count($log, 'middaglib_token was read under a name'), 'once a day, and not at each read');
        self::assertStringContainsString('acme_shop_token', $log);
        self::assertStringNotContainsString('secret of before', $log);
        // The name of this one says nothing to the filter of the log.
        self::assertStringNotContainsString('plain-old', $this->logOf(static fn () => self::assertSame('plain-old', $resolver->get('sender'))));

        $this->logOf(static fn () => self::assertEquals(new ConfigOrigin(ConfigSource::Screen, 'middaglib_token'), $resolver->origin('token')));

        $GLOBALS['__wp_test_options']['acme_shop_token'] = 'new';
        $GLOBALS['__wp_test_options']['acme_shop_sender'] = '';
        $this->logOf(static function () use ($resolver): void {
            self::assertSame('new', $resolver->get('token'));
            self::assertSame('of br', $resolver->get('token', 'br'), 'the value of the entity wins over the one of all');
            self::assertSame('default', $resolver->get('sender', null, 'default'), 'who clears a field does not get the old value back');
        });
    }

    #[Test]
    public function theOldVariableOfTheServerStillWinsOverTheNewOption(): void
    {
        $resolver = WpConfigResolver::forComponent('acme-shop');
        $this->setEnv('MIDDAGLIB_KEY', 'server');

        foreach (['copied', ''] as $option) {
            $GLOBALS['__wp_test_options'] = ['middaglib_key' => $option, 'acme_shop_key' => $option];
            $GLOBALS['__wp_test_transients'] = [];

            $log = $this->logOf(static fn () => self::assertSame('server', $resolver->get('key')));
            self::assertStringContainsString('MIDDAGLIB_KEY was read under a name', $log);
            self::assertStringContainsString('ACME_SHOP_KEY', $log);
        }

        $this->setEnv('ACME_SHOP_KEY', 'renamed');
        self::assertSame('renamed', $resolver->get('key'));
    }

    #[Test]
    public function aPrefixOfThePluginNeverReadsTheSharedNames(): void
    {
        $GLOBALS['__wp_test_options']['middaglib_token'] = 'of another plugin';

        self::assertSame('', (new WpConfigResolver('ACME_', 'acme_'))->get('token'));
    }

    private function logOf(callable $work): string
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'config');
        $previous = ini_set('error_log', $file);

        try {
            $work();
        } finally {
            ini_set('error_log', (string) $previous);
            $log = (string) file_get_contents($file);
            unlink($file);
        }

        return $log;
    }

    private function setEnv(string $name, string $value): void
    {
        putenv($name . '=' . $value);
        $this->envVars[] = $name;
    }
}
