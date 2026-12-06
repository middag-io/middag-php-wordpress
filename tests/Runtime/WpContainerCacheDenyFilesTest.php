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
use Middag\WordPress\Tests\Runtime\Fixture\DumpKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;

/**
 * WP-011, "Compiled container and its dump", control b: three deny files.
 *
 * @internal
 */
#[CoversClass(WpContainerCache::class)]
final class WpContainerCacheDenyFilesTest extends DumpTestCase
{
    #[Test]
    public function ensureDirectoryWritesTheThreeDenyFiles(): void
    {
        DumpKernel::init();

        self::assertSame("<?php\n", file_get_contents($this->directory . '/index.php'));

        $htaccess = (string) file_get_contents($this->directory . '/.htaccess');
        self::assertStringContainsString('Require all denied', $htaccess);
        self::assertMatchesRegularExpression('/<IfModule !mod_authz_core\.c>\s+Order allow,deny\s+Deny from all\s+<\/IfModule>/', $htaccess);

        $webConfig = (string) file_get_contents($this->directory . '/web.config');
        self::assertNotFalse(simplexml_load_string($webConfig));
        self::assertStringContainsString('<add accessType="Deny" users="*" />', $webConfig);
    }

    #[Test]
    public function anExistingDenyFileIsKept(): void
    {
        mkdir($this->directory, 0o750, true);
        file_put_contents($this->directory . '/.htaccess', "# site rule\nRequire all denied\n");

        DumpKernel::init();

        self::assertSame("# site rule\nRequire all denied\n", file_get_contents($this->directory . '/.htaccess'));
        self::assertFileExists($this->directory . '/web.config');
    }
}
