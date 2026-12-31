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
