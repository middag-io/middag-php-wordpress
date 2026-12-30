<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Runtime;

namespace Middag\WordPress\Tests\Integration\Runtime;

use Middag\WordPress\Runtime\WpContainerCacheHealth;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The Site Health test of the container directory, on a real WordPress.
 *
 * @internal
 */
#[CoversClass(WpContainerCacheHealth::class)]
final class WpContainerCacheHealthTest extends TestCase
{
    private mixed $nginx;

    protected function setUp(): void
    {
        $this->nginx = $GLOBALS['is_nginx'] ?? null;
        $GLOBALS['is_nginx'] = true;
    }

    protected function tearDown(): void
    {
        $GLOBALS['is_nginx'] = $this->nginx;
        remove_all_filters('site_status_tests');
    }

    #[Test]
    public function onNginxADirectoryThatTheWebServesIsToldWithTheRuleToCopy(): void
    {
        $uploads = wp_upload_dir();
        $test = $this->testOf($uploads['basedir'] . '/middaglib-cache/acme/container');
        self::assertNotNull($test);
        $result = $test();
        $path = wp_parse_url($uploads['baseurl'], PHP_URL_PATH) . '/middaglib-cache/acme/container/';

        self::assertSame('recommended', $result['status']);
        self::assertStringContainsString('location ^~ "' . $path . '" {', html_entity_decode($result['description'], ENT_QUOTES));
        self::assertStringContainsString('$containerDirectory', $result['description']);
        self::assertStringNotContainsString(ABSPATH, $result['description'], 'the path of the disk is not shown');

        $inRoot = $this->testOf(ABSPATH . 'private');
        self::assertNotNull($inRoot);
        self::assertStringContainsString('/private/', $inRoot()['description']);
    }

    #[Test]
    public function aDirectoryOutsideTheWebAndAnotherServerAreNotTold(): void
    {
        self::assertNull($this->testOf(\dirname(ABSPATH) . '/container'));

        $GLOBALS['is_nginx'] = false;
        self::assertNull($this->testOf(WP_CONTENT_DIR . '/container'));
    }

    /**
     * @return null|callable(): array{status: string, description: string}
     */
    private function testOf(string $directory): ?callable
    {
        remove_all_filters('site_status_tests');
        (new WpContainerCacheHealth('acme', $directory))->register();

        return apply_filters('site_status_tests', ['direct' => [], 'async' => []])['direct']['middaglib_container_acme']['test'] ?? null;
    }
}
