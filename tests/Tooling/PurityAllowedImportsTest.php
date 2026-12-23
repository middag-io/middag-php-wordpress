<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Tooling;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The packages src/ may import, as the OSS purity job reads them from
 * `PURITY_ALLOWED_IMPORTS` in the CI workflow, are the direct require of
 * composer.json: a package added to one and not to the other fails here
 * before it fails the purity job.
 *
 * @internal
 */
#[CoversNothing] // Runs no line of src/: it reads source, reflection or documents.
final class PurityAllowedImportsTest extends TestCase
{
    #[Test]
    public function theAllowedImportsAreTheDirectRequire(): void
    {
        $root = \dirname(__DIR__, 2);

        /** @var array{require: array<string, string>} $composer */
        $composer = json_decode((string) file_get_contents($root . '/composer.json'), true, flags: JSON_THROW_ON_ERROR);
        $required = array_values(array_filter(array_keys($composer['require']), static fn (string $name): bool => str_contains($name, '/')));
        sort($required);

        $workflow = (string) file_get_contents($root . '/.github/workflows/ci.yml');
        self::assertSame(1, preg_match('/^  PURITY_ALLOWED_IMPORTS: \|\n((?:    \S+\n)+)/m', $workflow, $block), 'the CI workflow has no PURITY_ALLOWED_IMPORTS block');
        $allowed = array_values(array_filter(array_map('trim', explode("\n", $block[1]))));
        sort($allowed);

        self::assertSame($required, $allowed);
    }
}
