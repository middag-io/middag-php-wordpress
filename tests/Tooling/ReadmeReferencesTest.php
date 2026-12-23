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
#[CoversNothing] // Runs no line of src/: it reads source, reflection or documents.
final class ReadmeReferencesTest extends TestCase
{
    /**
     * Type-like names the README uses that live outside src/ (the framework,
     * PHP, a PSR) or are not types at all.
     *
     * @var list<string>
     */
    private const array NOT_IN_SRC = [
        // The framework's contract a durable failure transport factory implements.
        'DurableFailureTransportFactoryInterface',
        'HostComponentContextInterface',
        'LoggerFactory',
        'LogicException',
        'NOTICE',
        // Symfony's URL generator contract, which WpRouter implements and the
        // README names when it says a Symfony name keeps its behaviour here.
        'UrlGeneratorInterface',
        'UserContextStamp',
    ];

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
    #[DataProvider('shortNames')]
    public function shortNameResolves(string $name): void
    {
        $known = array_merge(
            array_map(static fn (string $fqcn): string => substr(strrchr($fqcn, '\\'), 1), $this->sourceTypes()),
            $this->testClassNames(),
            self::NOT_IN_SRC,
        );

        self::assertContains($name, $known, \sprintf('README names `%s`, which is not a type of src/, a test class or a listed external name.', $name));
    }

    /**
     * CamelCase names in backticks, without a namespace separator.
     *
     * @return iterable<string, array{string}>
     */
    public static function shortNames(): iterable
    {
        preg_match_all('/`([A-Z][A-Za-z0-9]*[a-z][A-Za-z0-9]*)`/', self::readme(), $m);

        foreach (array_unique($m[1]) as $name) {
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
    private function testClassNames(): array
    {
        $names = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(\dirname(__DIR__), FilesystemIterator::SKIP_DOTS));

        foreach ($files as $file) {
            if ('php' === $file->getExtension()) {
                $names[] = $file->getBasename('.php');
            }
        }

        return $names;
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
