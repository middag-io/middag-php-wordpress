<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Architecture;

use FilesystemIterator;
use Middag\Framework\Kernel\Facade\AbstractFacade;
use PhpToken;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;

/**
 * Portability of src/.
 *
 * - No lateral coupling: the only MIDDAG namespaces src/ may name are its
 *   own, the framework's and the ui's. Another host adapter (the Moodle one,
 *   for example), or any other package of the vendor, is out. The runtime
 *   allowlist of the CI purity job enforces the same rule on composer.json,
 *   the lock and every import; this test keeps it in the unit suite too.
 * - No concrete facade in src/: a facade binds a plugin's container slot, so
 *   it belongs to the consumer plugin, never to the adapter.
 *
 * @internal
 */
#[CoversNothing] // Runs no line of src/: it reads source, reflection or documents.
final class PortabilityTest extends TestCase
{
    private const string SRC = __DIR__ . '/../../src';

    /** The MIDDAG namespaces src/ may name. */
    private const array ALLOWED_MIDDAG_NAMESPACES = ['Middag\WordPress', 'Middag\Framework', 'Middag\Ui'];

    #[Test]
    public function srcNamesNoOtherMiddagPackage(): void
    {
        $hits = [];

        foreach ($this->sourceFiles() as $relative => $path) {
            foreach (PhpToken::tokenize((string) file_get_contents($path)) as $token) {
                if (!$token->is([T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])) {
                    continue;
                }

                $name = ltrim($token->text, '\\');

                if (stripos($name, 'Middag\\') !== 0) {
                    continue;
                }

                $allowed = array_filter(
                    self::ALLOWED_MIDDAG_NAMESPACES,
                    static fn (string $prefix): bool => $name === $prefix || str_starts_with($name, $prefix . '\\'),
                );

                if ($allowed === []) {
                    $hits[] = sprintf('%s:%d %s', $relative, $token->line, $name);
                }
            }
        }

        self::assertSame([], $hits, "src/ names a MIDDAG package outside its allowlist:\n" . implode("\n", $hits));
    }

    /**
     * Reflection over every class under src/, so a facade that extends the
     * base indirectly, or through an aliased import, is found too.
     */
    #[Test]
    public function srcDeclaresNoConcreteFacade(): void
    {
        $hits = [];
        $loaded = 0;

        foreach (array_keys($this->sourceFiles()) as $relative) {
            $class = 'Middag\WordPress\\' . str_replace('/', '\\', substr($relative, 0, -4));

            if (!class_exists($class)) {
                continue;
            }

            ++$loaded;
            $reflection = new ReflectionClass($class);

            if (!$reflection->isAbstract() && $reflection->isSubclassOf(AbstractFacade::class)) {
                $hits[] = $class;
            }
        }

        self::assertGreaterThan(50, $loaded, 'too few classes of src/ were loaded');
        self::assertSame([], $hits, "src/ declares a concrete facade; facades belong to the consumer plugin:\n" . implode("\n", $hits));
    }

    /**
     * @return array<string, string> path relative to src/ => absolute path
     */
    private function sourceFiles(): array
    {
        $root = (string) realpath(self::SRC);
        $files = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));

        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $files[substr($file->getPathname(), strlen($root) + 1)] = $file->getPathname();
            }
        }

        ksort($files);

        return $files;
    }
}
