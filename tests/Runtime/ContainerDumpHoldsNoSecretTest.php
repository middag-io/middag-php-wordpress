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

use Middag\WordPress\Runtime\WpContainerCache;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Tests\Runtime\Fixture\DumpKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;

/**
 * WP-011, "Compiled container and its dump", control c: no value of
 * `wp-config.php`, of an option or of the site salt reaches the dump.
 *
 * @internal
 */
#[CoversClass(WpContainerCache::class)]
#[CoversClass(WpKernel::class)]
final class ContainerDumpHoldsNoSecretTest extends DumpTestCase
{
    private const string MARKER = 'secret-marker-7f3a';

    protected function tearDown(): void
    {
        unset($GLOBALS['__wp_test_options']);
        putenv('MIDDAG_TEST_SECRET');
        parent::tearDown();
    }

    #[Test]
    public function noWpConfigOrOptionValueIsInTheDump(): void
    {
        $GLOBALS['__wp_test_salt'] = ['auth' => self::MARKER . '-salt', 'nonce' => self::MARKER . '-nonce'];
        $GLOBALS['__wp_test_options'] = [
            'siteurl' => 'https://' . self::MARKER . '.test',
            'home' => 'https://' . self::MARKER . '.test',
            'admin_email' => self::MARKER . '@example.test',
            'blogname' => self::MARKER,
        ];
        putenv('MIDDAG_TEST_SECRET=' . self::MARKER . '-env');

        DumpKernel::init();

        $files = [...$this->dumpFiles(), ...(glob($this->directory . '/*.meta*') ?: [])];
        self::assertNotSame([], $files);

        foreach ($files as $file) {
            self::assertStringNotContainsString(self::MARKER, (string) file_get_contents($file), basename($file));
        }
    }
}
