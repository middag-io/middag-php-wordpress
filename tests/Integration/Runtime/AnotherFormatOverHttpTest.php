<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Runtime;

use Middag\WordPress\Tests\Integration\Database\Fixture\RenamedCopies;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * A site where another plugin keeps the transactions in a format that this
 * version does not know: the pages open, and the administrator reads why the
 * plugin cannot save together.
 *
 * @internal
 */
final class AnotherFormatOverHttpTest extends AdministrationOverHttpTestCase
{
    private static string $copies = '';

    public static function setUpBeforeClass(): void
    {
        self::$copies = RenamedCopies::write();
        putenv('COPIES=' . self::$copies);
        parent::setUpBeforeClass();
    }

    public static function tearDownAfterClass(): void
    {
        parent::tearDownAfterClass();
        putenv('COPIES');
        RenamedCopies::remove(self::$copies);
    }

    /**
     * Two plugins with two formats, on a page where nobody used the database:
     * exactly one says that it cannot save, and names the other.
     */
    #[Test]
    #[DataProvider('orders')]
    public function beforeAnybodySavesOneOfTheTwoSaysIt(string $plugins, string $refused, string $other): void
    {
        foreach (['/' => 0, '/wp-admin/index.php' => 1, '/wp-admin/plugins.php' => 1] as $path => $times) {
            $body = (string) file_get_contents('http://127.0.0.1:' . self::$port . $path . '?plugins=' . $plugins, false, stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 60]]));
            $headers = \function_exists('http_get_last_response_headers') ? (http_get_last_response_headers() ?? []) : $http_response_header;

            self::assertContains('X-State: none', $headers, $path . substr($body, 0, 2000));
            self::assertStringContainsString('</html>', $body, $path);
            self::assertSame($times, substr_count($body, 'cannot save together'), $path);
            self::assertSame($times, substr_count($body, sprintf('The plugin &quot;%s&quot; cannot save together: the plugin &quot;%s&quot; keeps the transactions of this site in another format.', $refused, $other)), $path);
        }
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function orders(): iterable
    {
        yield 'this format first' => ['First,Next', 'tx-other', 'tx-acme'];

        yield 'the later one first' => ['Next,First', 'tx-acme', 'tx-other'];
    }

    #[Test]
    #[DataProvider('formats')]
    public function thePagesOpenAndTheAdministrationSaysWhy(string $format): void
    {
        foreach (['/' => false, '/wp-admin/index.php' => true, '/wp-admin/plugins.php' => true] as $path => $says) {
            $body = (string) file_get_contents('http://127.0.0.1:' . self::$port . $path . '?format=' . $format, false, stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 60]]));
            $headers = \function_exists('http_get_last_response_headers') ? (http_get_last_response_headers() ?? []) : $http_response_header;

            self::assertStringContainsString(' 200 ', $headers[0] . ' ', $path . substr($body, 0, 2000));
            self::assertContains('X-Plugin-Started: yes', $headers);
            self::assertStringContainsString('</html>', $body, $path);
            self::assertSame($says ? 1 : 0, substr_count($body, 'The plugin &quot;tx-acme&quot; cannot save together: another active plugin keeps the transactions of this site in another format.'), $path);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function formats(): iterable
    {
        yield 'an older one' => ['older'];

        yield 'one that cannot be read' => ['unreadable'];
    }
}
