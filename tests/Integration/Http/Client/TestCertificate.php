<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Http\Client;

use PHPUnit\Framework\Assert;

/**
 * The certificate of the local servers of the HTTP client tests, made for the
 * run. The client accepts only `https://`, so a test server answers in TLS, and
 * the site trusts it through the filter of WordPress, `https_ssl_verify`.
 *
 * @internal
 */
final class TestCertificate
{
    private const string NAMES = 'DNS:localhost, DNS:site.test, DNS:public.test, DNS:api.allowed.test, IP:127.0.0.1, IP:::1';

    private static ?string $file = null;

    /**
     * The certificate and its key, in one PEM file. It is its own authority.
     */
    public static function file(): string
    {
        if (self::$file !== null) {
            return self::$file;
        }

        $config = (string) tempnam(sys_get_temp_dir(), 'wp-cnf-');
        file_put_contents($config, "[req]\ndistinguished_name = name\n[name]\n[self]\nbasicConstraints = critical, CA:TRUE\nsubjectAltName = " . self::NAMES . "\n");
        // Up to PHP 8.3, a configuration with no size of key is refused, for a curve too.
        $options = ['config' => $config, 'private_key_bits' => 2048, 'x509_extensions' => 'self', 'digest_alg' => 'sha256', 'private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'];
        $key = openssl_pkey_new($options);
        Assert::assertNotFalse($key);
        $request = openssl_csr_new(['commonName' => 'localhost'], $key, $options);
        Assert::assertNotFalse($request);
        $certificate = openssl_csr_sign($request, null, $key, 1, $options, random_int(1, PHP_INT_MAX));
        Assert::assertNotFalse($certificate);
        openssl_x509_export($certificate, $public);
        openssl_pkey_export($key, $private, null, $options);
        unlink($config);

        $file = (string) tempnam(sys_get_temp_dir(), 'wp-pem-');
        file_put_contents($file, $public . $private);
        register_shutdown_function(static fn (): bool => @unlink($file));

        return self::$file = $file;
    }
}
