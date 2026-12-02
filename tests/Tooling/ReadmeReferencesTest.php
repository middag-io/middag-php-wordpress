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

use FilesystemIterator;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Every class named in the README (a fully qualified `Middag\WordPress\...`
 * name, or a `Name::Case` reference) resolves to a real type or namespace. An unresolved
 * name fails the test, so a rename or a typo cannot linger in the docs.
 *
 * @internal
 */
#[CoversNothing]
final class ReadmeReferencesTest extends TestCase
{
    #[Test]
    public function readmeNamesAtLeastOneClass(): void
    {
        self::assertNotSame([], iterator_to_array(self::qualifiedNames()));
    }

    #[Test]
    #[DataProvider('qualifiedNames')]
    public function qualifiedNameResolves(string $name): void
    {
        $namespaceDir = \dirname(__DIR__, 2) . '/src/' . str_replace('\\', '/', substr($name, \strlen('Middag\WordPress\\')));

        self::assertTrue(
            class_exists($name) || interface_exists($name) || enum_exists($name) || trait_exists($name) || is_dir($namespaceDir),
            \sprintf('README names %s, which is neither a type nor a namespace of src/.', $name),
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function qualifiedNames(): iterable
    {
        preg_match_all('/Middag\\\WordPress\\\[A-Za-z0-9_\\\]*[A-Za-z0-9_]/', self::readme(), $m);

        foreach (array_unique($m[0]) as $name) {
            yield $name => [$name];
        }
    }

    #[Test]
    #[DataProvider('enumCases')]
    public function enumCaseResolves(string $short, string $case): void
    {
        $matches = array_filter(
            $this->sourceTypes(),
            static fn (string $fqcn): bool => str_ends_with($fqcn, '\\' . $short),
        );

        self::assertCount(1, $matches, \sprintf('README names %s::%s, but %s is not a unique type in src/.', $short, $case, $short));

        $fqcn = array_values($matches)[0];
        self::assertTrue(enum_exists($fqcn), \sprintf('%s is not an enum.', $fqcn));
        self::assertTrue(
            \defined($fqcn . '::' . $case),
            \sprintf('README names %s::%s, which is not a case.', $short, $case),
        );
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function enumCases(): iterable
    {
        preg_match_all('/\b([A-Z]\w*)::([A-Z]\w*)\b(?!\s*\()/', self::readme(), $m, PREG_SET_ORDER);

        $seen = [];
        foreach ($m as [, $short, $case]) {
            if (isset($seen[$short . '::' . $case])) {
                continue;
            }
            $seen[$short . '::' . $case] = true;

            yield $short . '::' . $case => [$short, $case];
        }
    }

    private static function readme(): string
    {
        $text = file_get_contents(\dirname(__DIR__, 2) . '/README.md');
        self::assertIsString($text);

        return $text;
    }

    /**
     * @return list<string>
     */
    private function sourceTypes(): array
    {
        $types = [];
        $root = \dirname(__DIR__, 2) . '/src';
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));

        foreach ($files as $file) {
            if ('php' !== $file->getExtension()) {
                continue;
            }
            $relative = substr($file->getPathname(), \strlen($root) + 1, -4);
            $types[] = 'Middag\WordPress\\' . str_replace('/', '\\', $relative);
        }

        return $types;
    }
}
