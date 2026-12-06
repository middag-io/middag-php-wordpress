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

use Middag\WordPress\Runtime\WpBootFailureNotice;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Tests\Runtime\Fixture\FaultyKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * WP-011, "Failure": the notice of a failed boot is for administrators only,
 * escaped, and carries neither the exception message nor a path.
 *
 * @internal
 */
#[CoversClass(WpBootFailureNotice::class)]
#[CoversClass(WpKernel::class)]
final class BootFailureNoticeTest extends TestCase
{
    private false|string $originalLog = false;

    protected function setUp(): void
    {
        $GLOBALS['__wp_test_actions'] = [];
        $GLOBALS['__wp_test_caps'] = [];
        $GLOBALS['wp_filter'] = [];
        $GLOBALS['shortcode_tags'] = [];
        FaultyKernel::$failAt = FaultyKernel::BUILD;
        FaultyKernel::$duringWire = null;
        WpKernel::resetAll();
        $this->originalLog = ini_set('error_log', '/dev/null');
    }

    protected function tearDown(): void
    {
        ini_set('error_log', (string) $this->originalLog);
        WpKernel::resetAll();
        unset($GLOBALS['__wp_test_actions'], $GLOBALS['__wp_test_caps'], $GLOBALS['__wp_test_multisite'], $GLOBALS['wp_filter'], $GLOBALS['shortcode_tags']);
    }

    #[Test]
    public function onlyAnAdministratorSeesIt(): void
    {
        FaultyKernel::init();

        self::assertSame('', $this->render('admin_notices'));

        $GLOBALS['__wp_test_caps'] = ['activate_plugins' => true];
        self::assertStringContainsString('&quot;faulty&quot;', $this->render('admin_notices'));
    }

    #[Test]
    public function onANetworkItNeedsManageNetworkPlugins(): void
    {
        $GLOBALS['__wp_test_multisite'] = true;
        FaultyKernel::init();

        self::assertArrayNotHasKey('admin_notices', $GLOBALS['__wp_test_actions']);

        $GLOBALS['__wp_test_caps'] = ['activate_plugins' => true];
        self::assertSame('', $this->render('network_admin_notices'));

        $GLOBALS['__wp_test_caps'] = ['manage_network_plugins' => true];
        self::assertStringContainsString('faulty', $this->render('network_admin_notices'));
    }

    #[Test]
    public function theNoticeCarriesNoAbsolutePath(): void
    {
        $GLOBALS['__wp_test_caps'] = ['activate_plugins' => true];
        FaultyKernel::init();

        $html = $this->render('admin_notices');

        self::assertStringNotContainsString('/srv/www', $html);
        self::assertStringNotContainsString(\dirname(FaultyKernel::PLUGIN_FILE), $html);
        self::assertStringNotContainsString(FaultyKernel::class, $html);
    }

    #[Test]
    public function theNoticeShowsNoExceptionMessage(): void
    {
        $GLOBALS['__wp_test_caps'] = ['activate_plugins' => true];
        FaultyKernel::init();

        self::assertStringNotContainsString('build failed', $this->render('admin_notices'));
    }

    #[Test]
    public function theNoticeIsEscaped(): void
    {
        $GLOBALS['__wp_test_caps'] = ['activate_plugins' => true];

        ob_start();
        (new WpBootFailureNotice('<script>x</script>'))->render();
        $html = (string) ob_get_clean();

        self::assertStringNotContainsString('<script>', $html);
    }

    private function render(string $hook): string
    {
        ob_start();

        foreach ($GLOBALS['__wp_test_actions'][$hook] ?? [] as $registered) {
            ($registered['callback'])();
        }

        return (string) ob_get_clean();
    }
}
