<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Http\Client;

use Middag\WordPress\Http\Client\WpDestinationGuard;
use Middag\WordPress\Http\Client\WpHttpOptions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use ReflectionProperty;

/**
 * WP-012 rules 15 and 19 on a real WordPress, each case in a process of its
 * own with `WP_PROXY_*` defined before WordPress loads. The `php -S` target
 * on 127.0.0.1 is the proxy: it records the absolute request target a
 * proxied request carries.
 *
 * @internal
 */
#[CoversClass(WpDestinationGuard::class)]
#[CoversClass(WpHttpOptions::class)]
final class WpDestinationGuardProxyTest extends GuardOnWordPressTestCase
{
    #[Test]
    public function proxyPathValidatesUrlAndFailsClosedOnDisagreement(): void
    {
        // The home host is not the site URL host here: WordPress never sends
        // a request to the site through the proxy, and WP_ACCESSIBLE_HOSTS
        // lets the home host through WP_HTTP_BLOCK_EXTERNAL.
        $proxy = ['WP_PROXY_HOST' => '127.0.0.1', 'WP_PROXY_PORT' => (string) self::$port, 'WP_ACCESSIBLE_HOSTS' => self::HOME];
        $home = 'http://' . self::HOME;

        // A public destination goes through the proxy, which may itself sit
        // on a private address.
        $result = $this->probe(['constants' => $proxy, 'home' => $home, 'dns' => [self::HOME => ['93.184.215.14']], 'url' => $home . '/via-proxy']);
        self::assertTrue($result['ok'], json_encode($result));
        self::assertSame('ok v4', $result['body']);
        self::assertSame(['v4 ' . $home . '/via-proxy'], $this->reached(), 'The request did not go through the proxy.');

        // A private destination is refused before the proxy is asked, by name
        // and by literal.
        foreach ([[[self::HOME => ['10.0.0.5']], $home . '/private'], [[self::HOME => ['93.184.215.14']], 'http://169.254.169.254/latest/meta-data/'], [[self::HOME => ['fd00::1']], $home . '/ula']] as [$dns, $url]) {
            file_put_contents($this->log(), '');
            $result = $this->probe(['constants' => $proxy, 'home' => $home, 'dns' => $dns, 'url' => $url]);
            self::assertFalse($result['ok'], $url);
            self::assertTrue($result['transport'], json_encode($result));
            self::assertSame([], $this->hits(), $url . ' reached the proxy.');
        }

        // A bypassed host goes direct and is pinned like any other.
        file_put_contents($this->log(), '');
        $result = $this->probe(['constants' => $proxy + ['WP_PROXY_BYPASS_HOSTS' => 'other.example, *.site.test, ' . self::HOME], 'home' => $home, 'allow' => [self::HOME], 'dns' => [self::HOME => ['::1']], 'url' => $this->url(self::HOME, '/direct')]);
        self::assertTrue($result['ok'], json_encode($result));
        self::assertSame(['v6 /direct'], $this->reached());

        // The guard reads `localhost` as 10.9.9.9, where the system resolver
        // says loopback. Up to framework rc.17 the client connected to the
        // loopback and the guard refused the connected address, which is
        // neither the proxy it knows nor public ("blocked"). From rc.18 the
        // client connects to the guard's first address (FW-023, the proxy
        // pinned by name), so the loopback proxy is never reached and nothing
        // answers at 10.9.9.9. Both refuse, and neither lets the request
        // through the address the guard did not name.
        file_put_contents($this->log(), '');
        $result = $this->probe(['constants' => ['WP_PROXY_HOST' => 'localhost', 'WP_PROXY_PORT' => (string) self::$port, 'WP_ACCESSIBLE_HOSTS' => self::HOME], 'home' => $home, 'dns' => [self::HOME => ['93.184.215.14'], 'localhost' => ['10.9.9.9']], 'url' => $home . '/disagree']);
        self::assertFalse($result['ok'], json_encode($result));
        self::assertTrue($result['transport'], json_encode($result));
        self::assertTrue(
            str_contains((string) $result['message'], 'blocked') || $this->hits() === [],
            'The request went through an address the guard did not name: ' . json_encode($result),
        );
    }

    #[Test]
    public function aProxyOfTheCallerDoesNotReplaceTheSiteProxy(): void
    {
        // The site proxy is a documentation address nobody answers on; the
        // caller names the loopback server as its own proxy, with and without
        // no_proxy. Either request would reach it if the caller's proxy were
        // used: both are refused before any connection.
        $constants = ['WP_PROXY_HOST' => '192.0.2.10', 'WP_PROXY_PORT' => '3128', 'WP_ACCESSIBLE_HOSTS' => self::HOME];
        $home = 'http://' . self::HOME;

        foreach ([['proxy' => 'http://127.0.0.1:' . self::$port], ['proxy' => 'http://127.0.0.1:' . self::$port, 'no_proxy' => '']] as $options) {
            file_put_contents($this->log(), '');
            $result = $this->probe(['constants' => $constants, 'home' => $home, 'dns' => [self::HOME => ['93.184.215.14']], 'url' => $home . '/latest/meta-data/', 'options' => $options, 'timeout' => 1.0]);
            self::assertFalse($result['ok'], json_encode($result));
            self::assertTrue($result['transport'], json_encode($result));
            self::assertStringContainsString('"proxy" option is refused', (string) $result['message']);
            self::assertSame([], $this->hits(), "The caller's proxy was used.");
        }
    }

    #[Test]
    public function aNoProxyOfTheCallerNeverReachesTheEnvironmentProxy(): void
    {
        // Without WP_PROXY_*, no_proxy is `*`, so the proxy variables of the
        // environment are never read. Here they name the loopback server: an
        // empty no_proxy of the caller, in the request or in withOptions(),
        // would send the request to it. It is refused before any connection.
        $proxy = 'http://127.0.0.1:' . self::$port;
        $env = ['http_proxy' => $proxy, 'HTTP_PROXY' => $proxy, 'https_proxy' => $proxy, 'HTTPS_PROXY' => $proxy, 'all_proxy' => $proxy, 'ALL_PROXY' => $proxy];
        $home = 'http://' . self::HOME;

        foreach ([false, true] as $withOptions) {
            file_put_contents($this->log(), '');
            $result = $this->probe(['constants' => ['WP_ACCESSIBLE_HOSTS' => self::HOME], 'home' => $home, 'dns' => [self::HOME => ['93.184.215.14']], 'url' => $home . '/latest/meta-data/', 'options' => ['no_proxy' => ''], 'withOptions' => $withOptions, 'timeout' => 1.0], $env);
            self::assertFalse($result['ok'], json_encode($result));
            self::assertTrue($result['transport'], json_encode($result));
            self::assertStringContainsString('"no_proxy" option is refused', (string) $result['message']);
            self::assertSame([], $this->hits(), 'The environment proxy was used.');
        }
    }

    #[Test]
    public function theProxyOptionsComeFromTheWordPressConstants(): void
    {
        $result = $this->probe(['dumpOptions' => true, 'siteurl' => 'http://' . self::HOME, 'constants' => [
            'WP_PROXY_HOST' => 'proxy.internal',
            'WP_PROXY_PORT' => '3128',
            'WP_PROXY_USERNAME' => 'user@corp',
            'WP_PROXY_PASSWORD' => 'p:ss/word',
            'WP_PROXY_BYPASS_HOSTS' => 'api.example, *.corp.example, partly*.example, 10.0.0.0/8',
        ]]);

        self::assertSame('http://user%40corp:p%3Ass%2Fword@proxy.internal:3128', $result['options']['proxy']);
        self::assertSame('localhost,' . self::HOME . ',api.example,.corp.example', $result['options']['no_proxy']);

        $direct = $this->probe(['dumpOptions' => true]);
        self::assertArrayNotHasKey('proxy', $direct['options']);
        self::assertSame('*', $direct['options']['no_proxy'], 'Without a WordPress proxy the environment proxy variables are not read.');
    }

    private function log(): string
    {
        return (string) (new ReflectionProperty(GuardOnWordPressTestCase::class, 'log'))->getValue();
    }
}
