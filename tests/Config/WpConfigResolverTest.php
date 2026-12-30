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
        unset($GLOBALS['__wp_test_options']);
    }

    #[Test]
    public function envVarWinsOverOptionAndDefault(): void
    {
        $this->setEnv('ACME_SMTP_HOST', 'env.example.test');
        $GLOBALS['__wp_test_options']['acme_smtp_host'] = 'option.example.test';

        $resolver = new WpConfigResolver('ACME_', 'acme_');

        self::assertSame('env.example.test', $resolver->get('smtp_host', null, 'default.example.test'));
    }

    #[Test]
    public function optionIsUsedWhenNoEnvVarExists(): void
    {
        $GLOBALS['__wp_test_options']['acme_smtp_host'] = 'option.example.test';

        $resolver = new WpConfigResolver('ACME_', 'acme_');

        self::assertSame('option.example.test', $resolver->get('smtp_host'));
    }

    #[Test]
    public function defaultIsReturnedWhenNothingResolves(): void
    {
        $resolver = new WpConfigResolver('ACME_', 'acme_');

        self::assertSame('fallback', $resolver->get('missing_key', null, 'fallback'));
        self::assertSame('', $resolver->get('missing_key'));
    }

    #[Test]
    public function perEntityKeyWinsOverTheGlobalKey(): void
    {
        $this->setEnv('ACME_PROVIDER_KEY', 'global-secret');
        $this->setEnv('ACME_PROVIDER_KEY_ACME', 'acme-secret');

        $resolver = new WpConfigResolver('ACME_', 'acme_');

        self::assertSame('acme-secret', $resolver->get('provider_key', 'acme'));
    }

    #[Test]
    public function globalKeyIsTheFallbackForAnUnknownEntitySlug(): void
    {
        $this->setEnv('ACME_PROVIDER_KEY', 'global-secret');

        $resolver = new WpConfigResolver('ACME_', 'acme_');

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
        $this->setEnv('ACME_PRESENT', 'yes');

        $resolver = new WpConfigResolver('ACME_', 'acme_');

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
    public function zeroIsAValueAndNotAnAbsence(): void
    {
        $resolver = new WpConfigResolver('ACME_', 'acme_');
        $GLOBALS['__wp_test_options']['acme_retries'] = '0';
        self::assertSame('0', $resolver->get('retries', null, '3'));
        self::assertTrue($resolver->has('retries'));
        self::assertEquals(new ConfigOrigin(ConfigSource::Screen, 'acme_retries'), $resolver->origin('retries'));

        $GLOBALS['__wp_test_options']['acme_retries'] = '4';
        $this->setEnv('ACME_RETRIES', '0');
        self::assertSame('0', $resolver->get('retries', null, '3'));
        self::assertEquals(new ConfigOrigin(ConfigSource::Environment, 'ACME_RETRIES', [ConfigSource::Screen]), $resolver->origin('retries'));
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
    public function aComponentReadsOnlyItsOwnNames(): void
    {
        $this->setEnv('MIDDAGLIB_TOKEN', 'of every plugin');
        $GLOBALS['__wp_test_options'] = ['middaglib_token' => 'of every plugin', 'middaglib_token_br' => 'of every plugin'];
        $resolver = WpConfigResolver::forComponent('acme-shop');

        self::assertSame('default', $resolver->get('token', 'br', 'default'));
        self::assertEquals(new ConfigOrigin(ConfigSource::Default), $resolver->origin('token', 'br'));

        $GLOBALS['__wp_test_options']['acme_shop_token'] = 'option';
        self::assertSame('option', $resolver->get('token', 'br'));

        $this->setEnv('ACME_SHOP_TOKEN', 'variable');
        self::assertSame('variable', $resolver->get('token', 'br'));
    }

    private function setEnv(string $name, string $value): void
    {
        putenv($name . '=' . $value);
        $this->envVars[] = $name;
    }
}
