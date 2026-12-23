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

use PhpToken;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * WP-006 rule 5: a port the FW-024 kit has no piece for is proved by a named
 * test of this package. The row of each such port names at least one test as
 * `Class::method`, and every test it names exists under `tests/`.
 *
 * @internal
 */
#[CoversNothing] // Runs no line of src/: it reads source, reflection or documents.
final class PortsWithoutAKitPieceTest extends TestCase
{
    /**
     * The ports rule 5 lists, by the short name the table writes: the actor,
     * origin and PSR-3 logger ports are named in prose there.
     *
     * @var list<string>
     */
    private const array PORTS = [
        'HostEventBridgeInterface',
        'ConditionCompilerInterface',
        'SchemaBuilderAdapterInterface',
        'TransactionManagerInterface',
        'ComponentNameResolverInterface',
        'FacadeLoaderInterface',
        'ExceptionRendererInterface',
        'InputTimeZoneProviderInterface',
        'ActorResolverInterface',
        'OriginResolverInterface',
        'LoggerInterface',
        'RecurringCommandCatalog',
    ];

    #[Test]
    public function everyPortWithoutAKitPieceNamesAPackageTest(): void
    {
        $this->assertTheListFollowsRuleFive();

        $rows = PortTable::recordRows();
        self::assertGreaterThan(40, \count($rows), 'the WP-006 table was not read: the scan is broken');

        $files = $this->testFiles();
        $violations = [];

        foreach (self::PORTS as $port) {
            $matching = array_values(array_filter($rows, static fn (array $row): bool => \in_array($port, PortTable::shortNames($row['cells'][1] ?? ''), true)));
            if ([] === $matching) {
                $violations[] = $port . ': no row in the table';

                continue;
            }

            foreach ($matching as $row) {
                $label = \sprintf('%s (row %s)', $port, $row['cells'][0]);
                preg_match_all('/`(\w+)::(\w+)`/', $row['cells'][4] ?? '', $tests, PREG_SET_ORDER);

                if ([] === $tests) {
                    $violations[] = $label . ': the proof names no test as Class::method';

                    continue;
                }

                foreach ($tests as [, $class, $method]) {
                    $paths = $files[$class] ?? [];
                    if (1 !== \count($paths)) {
                        $violations[] = \sprintf('%s: %s::%s, %d files named %s.php under tests/', $label, $class, $method, \count($paths), $class);

                        continue;
                    }

                    if (!$this->declaresMethod($paths[0], $class, $method)) {
                        $violations[] = \sprintf('%s: %s has no method %s()', $label, $paths[0], $method);
                    }
                }
            }
        }

        self::assertSame([], $violations, 'every port without a kit piece names a package test that exists (WP-006 rule 5)');
    }

    /**
     * Every port rule 5 writes in backticks is in the list above, so the
     * list cannot drift from the record.
     */
    private function assertTheListFollowsRuleFive(): void
    {
        $record = PortTable::read(PortTable::RECORD);
        self::assertSame(1, preg_match('/^5\. \*\*A port without a kit piece.*?Each of those rows/ms', $record, $rule), 'WP-006 rule 5 was not found');

        $named = array_filter(PortTable::shortNames($rule[0]), static fn (string $name): bool => 1 === preg_match('/(Interface|Catalog)$/', $name));
        self::assertNotEmpty($named, 'no port read from rule 5: the scan is broken');
        self::assertSame([], array_values(array_diff($named, self::PORTS)), 'rule 5 names a port this test does not check');
    }

    /**
     * @return array<string, list<string>> paths relative to the root, keyed by the file's base name
     */
    private function testFiles(): array
    {
        $root = PortTable::root() . '/';
        $files = [];

        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . 'tests', RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            if ('php' === $file->getExtension()) {
                $files[$file->getBasename('.php')][] = substr($file->getPathname(), \strlen($root));
            }
        }

        return $files;
    }

    private function declaresMethod(string $path, string $class, string $method): bool
    {
        $tokens = PhpToken::tokenize((string) file_get_contents(PortTable::root() . '/' . $path));
        $declaresClass = false;
        $declaresMethod = false;

        foreach ($tokens as $i => $token) {
            if (!$token->is([T_CLASS, T_FUNCTION])) {
                continue;
            }

            $name = null;
            for ($j = $i + 1, $n = \count($tokens); $j < $n; ++$j) {
                if (!$tokens[$j]->isIgnorable()) {
                    $name = $tokens[$j]->text;

                    break;
                }
            }

            if ($token->is(T_CLASS) && $name === $class) {
                $declaresClass = true;
            } elseif ($token->is(T_FUNCTION) && $name === $method) {
                $declaresMethod = true;
            }
        }

        return $declaresClass && $declaresMethod;
    }
}
