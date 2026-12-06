<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Runtime;

use Middag\Framework\Shared\Util\Environment;
use Middag\WordPress\Runtime\WpContainerCache;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Runtime\WpLibraryFingerprint;
use Middag\WordPress\Tests\Runtime\Fixture\DumpKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;

/**
 * WP-011, "Compiled container and its dump", control e and the key: an HMAC
 * under the site salt over six values, and nothing else.
 *
 * @internal
 */
#[CoversClass(WpContainerCache::class)]
#[CoversClass(WpLibraryFingerprint::class)]
#[CoversClass(WpKernel::class)]
final class WpContainerCacheKeyTest extends DumpTestCase
{
    private const array VALUES = ['orders', '1.0.0', 'production', false, '/srv/www/plugins/orders', 'f1'];

    #[Test]
    public function theKeyIsKeyedByTheSiteSalt(): void
    {
        $key = WpContainerCache::keyFor(...self::VALUES);
        $data = json_encode(self::VALUES, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

        self::assertSame(substr(hash_hmac('sha256', $data, 'test-salt-auth'), 0, 16), $key);
        self::assertNotSame(substr(hash('sha256', $data), 0, 16), $key);

        $GLOBALS['__wp_test_salt'] = ['auth' => 'another-site'];
        self::assertNotSame($key, WpContainerCache::keyFor(...self::VALUES));
    }

    #[Test]
    public function eachValueChangesTheKey(): void
    {
        $base = WpContainerCache::keyFor(...self::VALUES);
        $changed = ['billing', '1.0.1', 'development', true, '/srv/www/plugins/orders-2', 'f2'];

        foreach ($changed as $index => $value) {
            $values = self::VALUES;
            $values[$index] = $value;
            self::assertNotSame($base, WpContainerCache::keyFor(...$values), 'value ' . $index);
        }
    }

    #[Test]
    public function theEnvironmentIsTheFrameworkEnvironment(): void
    {
        $GLOBALS['__wp_test_environment_type'] = 'staging';

        try {
            DumpKernel::init();
            $files = $this->dumpFiles();
            self::assertCount(1, $files);

            $version = get_file_data(DumpKernel::PLUGIN_FILE, ['Version' => 'Version'])['Version'];
            $expected = WpContainerCache::keyFor(
                'dumped',
                \is_string($version) && $version !== '' ? $version : '0',
                Environment::getEnvironment(),
                false,
                (string) realpath(\dirname(DumpKernel::PLUGIN_FILE)),
                (string) WpLibraryFingerprint::of(DumpKernel::VENDOR),
            );

            self::assertSame('MiddagWpContainer_dumped_' . substr(hash('sha256', 'dumped'), 0, 8) . '_' . $expected . '.php', basename($files[0]));
        } finally {
            unset($GLOBALS['__wp_test_environment_type']);
            Environment::reset();
        }
    }

    #[Test]
    public function aLibraryCopySwitchChangesTheKey(): void
    {
        $versions = ['middag-io/framework' => ['version' => '2.0.0.0', 'reference' => 'a']];

        self::assertNotSame(
            WpLibraryFingerprint::fromParts(['/site/vendor/middag-io/wordpress/src/Runtime', '/site/vendor/middag-io/framework/src/Kernel'], $versions),
            WpLibraryFingerprint::fromParts(['/plugins/other/vendor/middag-io/wordpress/src/Runtime', '/site/vendor/middag-io/framework/src/Kernel'], $versions),
        );
    }

    #[Test]
    public function anInPlaceLibraryUpdateChangesTheKey(): void
    {
        $before = WpLibraryFingerprint::of($this->vendor(['middag-io/framework' => ['version' => '2.0.0.0', 'reference' => 'a']]));
        $patch = WpLibraryFingerprint::of($this->vendor(['middag-io/framework' => ['version' => '2.0.1.0', 'reference' => 'a']]));
        $dev = WpLibraryFingerprint::of($this->vendor(['middag-io/framework' => ['version' => '2.0.0.0', 'reference' => 'b']]));
        $di = WpLibraryFingerprint::of($this->vendor([
            'middag-io/framework' => ['version' => '2.0.0.0', 'reference' => 'a'],
            'symfony/dependency-injection' => ['version' => '7.4.1.0', 'reference' => 'c'],
        ]));

        self::assertNotNull($before);
        self::assertCount(4, array_unique([$before, $patch, $dev, $di]));
    }

    #[Test]
    public function nothingElseChangesTheKey(): void
    {
        self::assertSame(WpContainerCache::keyFor(...self::VALUES), WpContainerCache::keyFor(...self::VALUES));

        $own = ['middag-io/framework' => ['version' => '2.0.0.0', 'reference' => 'a']];
        $base = WpLibraryFingerprint::of($this->vendor($own));

        self::assertSame($base, WpLibraryFingerprint::of($this->vendor($own + [
            'psr/log' => ['version' => '3.0.2.0', 'reference' => 'x'],
            'symfony/http-foundation' => ['version' => '7.4.9.0', 'reference' => 'y'],
        ])));
        self::assertNull(WpLibraryFingerprint::of($this->root . '/no-vendor'));
    }

    /**
     * @param array<string, array{version: string, reference: string}> $versions
     */
    private function vendor(array $versions): string
    {
        $vendor = $this->root . '/vendor-' . bin2hex(random_bytes(4));
        mkdir($vendor . '/composer', 0o750, true);
        file_put_contents($vendor . '/composer/installed.php', '<?php return ' . var_export(['versions' => $versions], true) . ';');

        return $vendor;
    }
}
