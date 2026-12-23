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

use Composer\InstalledVersions;
use FilesystemIterator;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Architecture guard: every package in the `require` section of composer.json
 * is used by `src/`. A runtime requirement that no source file references is
 * installed into every consumer for nothing; a token codec required "just in
 * case" is how a bundled token stack starts.
 *
 * A package counts as used when `src/` names one of the PSR-4 namespaces its
 * own composer.json declares. The platform entries (`php`, `ext-*`) are not
 * packages and are skipped. The guard fails closed: a required package with no
 * install path or no PSR-4 namespace fails, and so does an empty `src/`.
 *
 * The reverse also holds: every vendor namespace `src/` imports belongs to a
 * package that composer.json requires directly, so a class that only arrives
 * through a transitive dependency fails here.
 *
 * @internal
 */
#[CoversNothing] // Runs no line of src/: it reads source, reflection or documents.
final class NoUnusedRuntimeDependencyTest extends TestCase
{
    #[Test]
    #[DataProvider('requiredPackageProvider')]
    public function requiredPackageIsUsedBySource(string $package): void
    {
        $namespaces = $this->psr4Namespaces($package);

        self::assertNotSame([], $namespaces, sprintf('%s declares no PSR-4 namespace; the guard cannot tell whether src/ uses it.', $package));

        $source = $this->sourceCode();

        foreach ($namespaces as $namespace) {
            if (str_contains($source, $namespace)) {
                $this->addToAssertionCount(1);

                return;
            }
        }

        self::fail(sprintf(
            '%s is required in composer.json but no file under src/ uses its namespaces (%s). Remove the requirement, or move it to require-dev.',
            $package,
            implode(', ', $namespaces),
        ));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function requiredPackageProvider(): array
    {
        $composer = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($composer);
        self::assertIsArray($composer['require'] ?? null);

        $packages = [];

        foreach (array_keys($composer['require']) as $package) {
            if ($package === 'php') {
                continue;
            }

            if (str_starts_with((string) $package, 'ext-')) {
                continue;
            }

            $packages[(string) $package] = [(string) $package];
        }

        self::assertNotSame([], $packages, 'composer.json requires no package; the guard has nothing to check.');

        return $packages;
    }

    #[Test]
    public function everyImportedVendorNamespaceBelongsToARequiredPackage(): void
    {
        $composer = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($composer);
        self::assertIsArray($composer['require'] ?? null);
        $required = array_keys($composer['require']);

        $prefixes = [];

        foreach (InstalledVersions::getInstalledPackages() as $package) {
            $installPath = InstalledVersions::getInstallPath($package);

            if ($installPath === null || !is_file($installPath . '/composer.json')) {
                continue;
            }

            $manifest = json_decode((string) file_get_contents($installPath . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);
            $psr4 = is_array($manifest) && is_array($manifest['autoload']['psr-4'] ?? null) ? $manifest['autoload']['psr-4'] : [];

            foreach (array_keys($psr4) as $namespace) {
                if (rtrim((string) $namespace, '\\') !== '') {
                    $prefixes[(string) $namespace] = $package;
                }
            }
        }

        $imports = [];
        preg_match_all('/^use (?:function |const )?([A-Za-z_][A-Za-z0-9_]*(?:\\\[A-Za-z_][A-Za-z0-9_]*)+)/m', $this->sourceCode(false), $matches);

        foreach ($matches[1] as $import) {
            if (!str_starts_with($import, 'Middag\WordPress\\')) {
                $imports[$import] = true;
            }
        }

        // A test case the package ships for the plugins' own test suites
        // (src/**/Conformance/, as the framework's kits) imports PHPUnit,
        // which those suites install as a dev dependency; nothing else may.
        preg_match_all('/^use ([A-Za-z_][A-Za-z0-9_]*(?:\\\[A-Za-z_][A-Za-z0-9_]*)+)/m', $this->sourceCode(true), $kitImports);

        foreach ($kitImports[1] as $import) {
            if (!str_starts_with($import, 'PHPUnit\\') && !str_starts_with($import, 'Middag\WordPress\\')) {
                $imports[$import] = true;
            }
        }

        $undeclared = [];

        foreach (array_keys($imports) as $import) {
            $owner = null;

            foreach ($prefixes as $prefix => $package) {
                if (str_starts_with($import . '\\', $prefix)) {
                    $owner = $package;

                    break;
                }
            }

            if ($owner === null) {
                $undeclared[] = $import . ' (no installed package declares it)';
            } elseif (!in_array($owner, $required, true)) {
                $undeclared[] = $import . ' (' . $owner . ')';
            }
        }

        self::assertSame([], $undeclared, 'src/ imports vendor classes whose package is not in the require section of composer.json.');
    }

    /**
     * @return list<string>
     */
    private function psr4Namespaces(string $package): array
    {
        $installPath = InstalledVersions::isInstalled($package) ? InstalledVersions::getInstallPath($package) : null;

        if ($installPath === null || !is_file($installPath . '/composer.json')) {
            self::fail(sprintf('%s is required in composer.json but is not installed.', $package));
        }

        $manifest = json_decode((string) file_get_contents($installPath . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);
        $psr4 = is_array($manifest) && is_array($manifest['autoload']['psr-4'] ?? null) ? $manifest['autoload']['psr-4'] : [];

        $namespaces = [];

        foreach (array_keys($psr4) as $namespace) {
            $trimmed = rtrim((string) $namespace, '\\');

            if ($trimmed !== '') {
                $namespaces[] = $trimmed;
            }
        }

        return $namespaces;
    }

    /**
     * @param null|bool $conformance true: only the files under a Conformance directory; false: every other file; null: all
     */
    private function sourceCode(?bool $conformance = null): string
    {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/src', FilesystemIterator::SKIP_DOTS),
        );

        $source = '';

        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getExtension() === 'php' && ($conformance === null || $conformance === str_contains($file->getPathname(), '/Conformance/'))) {
                $source .= (string) file_get_contents($file->getPathname());
            }
        }

        self::assertNotSame('', $source, 'src/ holds no PHP source; the guard has nothing to scan.');

        return $source;
    }
}
