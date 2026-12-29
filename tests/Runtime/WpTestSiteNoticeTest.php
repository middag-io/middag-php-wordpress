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

use Middag\WordPress\Runtime\WpTestSiteNotice;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
final class WpTestSiteNoticeTest extends TestCase
{
    protected function setUp(): void
    {
        unset($GLOBALS['__wp_test_caps']);
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__wp_test_caps']);
    }

    #[Test]
    public function itNamesTheEnvironmentThePluginAndTheSetting(): void
    {
        $GLOBALS['__wp_test_caps'] = ['activate_plugins' => true];
        ob_start();
        (new WpTestSiteNotice('acme', '<b>staging'))->render();
        $html = (string) ob_get_clean();

        self::assertStringContainsString('&lt;b&gt;staging', $html);
        self::assertStringContainsString('acme', $html);
        self::assertStringContainsString('mail_safe_address', $html);
        self::assertStringContainsString('do not reach its customers', $html);
    }

    #[Test]
    public function whoCannotManagePluginsSeesNothing(): void
    {
        $GLOBALS['__wp_test_caps'] = ['activate_plugins' => false];
        $this->expectOutputString('');

        (new WpTestSiteNotice('acme', 'staging'))->render();
    }
}
