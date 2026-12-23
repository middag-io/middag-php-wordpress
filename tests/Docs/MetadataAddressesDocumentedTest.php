<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Docs;

use Middag\WordPress\Http\Client\WpDestinationGuard;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClassConstant;

/**
 * WP-012 rules 16 and 17: the documentation names every address the HTTP
 * guard refuses for any host, the exact list of the class.
 *
 * @internal
 */
#[CoversNothing] // Runs no line of src/: it reads source, reflection or documents.
final class MetadataAddressesDocumentedTest extends TestCase
{
    #[Test]
    public function theDocumentationNamesEveryAlwaysRefusedAddress(): void
    {
        $root = \dirname(__DIR__, 2);
        $addresses = ['169.254.0.0/16', 'fe80::/10'];

        foreach (['METADATA_IPV4', 'METADATA_IPV6'] as $constant) {
            /** @var list<string> $list */
            $list = (new ReflectionClassConstant(WpDestinationGuard::class, $constant))->getValue();
            $addresses = [...$addresses, ...$list];
        }

        foreach (['API-STABILITY.md', 'README.md', 'docs/decisions/WP-012-infrastructure-ports.md'] as $file) {
            $doc = (string) file_get_contents($root . '/' . $file);

            foreach ($addresses as $address) {
                self::assertStringContainsString('`' . $address . '`', $doc, $file . ' does not name ' . $address);
            }
        }
    }
}
