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
 * WP-006 rules 1, 2 and 11: the table "Ports and their WordPress ends" is the
 * closed list of the framework's ports, `API-STABILITY.md` carries an equal
 * copy of it, and the mark of each row follows the class of its port.
 *
 * @internal
 */
#[CoversNothing] // Runs no line of src/: it reads source, reflection or documents.
final class PortMatrixTest extends TestCase
{
    private const string DECLARATION = '~/\*\*((?:(?!\*/).)*?)\*/\s*(?:#\[[^\]]*\]\s*)*(?:(?:final|abstract|readonly)\s+)*(?:class|interface|trait|enum)\s+(\w+)~s';

    /**
     * Rule 2: the marks a row of each class may carry. Class A and C ends
     * carry the full promise ("full (port)" for an `@internal` concrete whose
     * promise is the port's); class B ends carry "host port" with two
     * implementations or the framework's mark with one; class D ends are
     * "host-specific"; class E ends carry the framework's mark.
     *
     * @var array<string, list<string>>
     */
    private const array MARKS = [
        'A' => ['full', 'full (port)'],
        'B' => ['host port', '`@api`'],
        'C' => ['full'],
        'D' => ['host-specific'],
        'E' => ['`@api` (framework)'],
    ];

    #[Test]
    public function everyFrameworkPortHasARowWithAWordPressEndOrARefusal(): void
    {
        $classes = PortTable::frameworkClasses();
        $interfaces = $this->frameworkContractInterfaces();
        self::assertNotEmpty($classes, 'the framework API-STABILITY.md "Ports" table was not read: the scan is broken');
        self::assertGreaterThan(20, \count($interfaces), 'too few Contract interfaces found in the framework: the scan is broken');

        // A Contract interface the framework classes "-" is not a host port:
        // the framework's own types implement or consume it, and rule 1 lists
        // only the contracts FW-024 puts in a class. An interface the
        // framework table does not class at all counts as a port.
        $ports = [];
        foreach ($interfaces as $interface) {
            $class = $classes[$interface] ?? '?';
            if ('-' !== $class) {
                $ports[$interface] = $class;
            }
        }

        // The classed contracts outside a Contract namespace: the Symfony
        // contracts FW-024 names, HostSessionStorage, RecurringCommandCatalog.
        foreach ($classes as $contract => $class) {
            if ('-' !== $class) {
                $ports[$contract] = $class;
            }
        }

        $rows = PortTable::recordRows();
        self::assertGreaterThan(40, \count($rows), 'the WP-006 table was not read: the scan is broken');

        $named = [];
        foreach ($rows as $row) {
            foreach (PortTable::shortNames($row['cells'][1] ?? '') as $name) {
                $named[$name] = true;
            }
        }

        $missing = [];
        foreach ($ports as $port => $class) {
            $parts = explode('\\', $port);
            if (!isset($named[end($parts)])) {
                $missing[] = \sprintf('%s (framework class %s)', $port, $class);
            }
        }

        sort($missing);
        self::assertSame([], $missing, 'framework ports with no row in the WP-006 table "Ports and their WordPress ends"');
    }

    #[Test]
    public function theApiStabilityMatrixEqualsTheTable(): void
    {
        $record = $this->flatten(PortTable::recordRows());
        self::assertGreaterThan(40, \count($record), 'the WP-006 table was not read: the scan is broken');

        $section = PortTable::section(PortTable::read('API-STABILITY.md'), 'Ports');
        self::assertNotNull($section, 'API-STABILITY.md has no "Ports" section: rule 11 copies the WP-006 table there');

        self::assertSame($record, $this->flatten(PortTable::rows($section)), 'the "Ports" table of API-STABILITY.md differs from the WP-006 table');
    }

    #[Test]
    public function marksFollowTheClassOfThePort(): void
    {
        $rows = PortTable::recordRows();
        self::assertGreaterThan(40, \count($rows), 'the WP-006 table was not read: the scan is broken');

        $violations = [];
        $checkedTypes = 0;

        foreach ($rows as $row) {
            $number = $row['cells'][0];
            $mark = $row['cells'][3] ?? '';
            $allowed = self::MARKS[$row['class']] ?? null;

            if (null === $allowed) {
                $violations[] = \sprintf('row %s: no class A to E above it', $number);

                continue;
            }

            if (!\in_array($mark, $allowed, true)) {
                $violations[] = \sprintf('row %s (class %s): mark "%s", expected one of "%s"', $number, $row['class'], $mark, implode('", "', $allowed));
            }

            // The WordPress classes of the row are `@api` unless the row
            // marks one `@internal` right after its name.
            preg_match_all('/`((?:[A-Z]\w*\\\)+[A-Z]\w*)(?:::[^`]*)?`(\s*\(`@internal`)?/', $row['cells'][2] ?? '', $types, PREG_SET_ORDER);
            foreach ($types as $type) {
                $doc = $this->docblockOf($type[1]);
                if (null === $doc) {
                    $violations[] = \sprintf('row %s: Middag\WordPress\%s does not exist', $number, $type[1]);

                    continue;
                }

                ++$checkedTypes;
                $expected = '' !== ($type[2] ?? '') ? '@internal' : '@api';
                if (1 !== preg_match('/' . preg_quote($expected, '/') . '\b/', $doc)) {
                    $violations[] = \sprintf('row %s: Middag\WordPress\%s does not carry %s', $number, $type[1], $expected);
                }
            }
        }

        self::assertGreaterThan(30, $checkedTypes, 'too few WordPress classes of the table found in src/: the scan is broken');
        self::assertSame([], $violations, 'marks must follow the class of the port (WP-006 rule 2)');
    }

    /**
     * @param list<array{class: string, cells: list<string>}> $rows
     *
     * @return list<string>
     */
    private function flatten(array $rows): array
    {
        return array_map(static fn (array $row): string => $row['class'] . ' | ' . implode(' | ', $row['cells']), $rows);
    }

    /**
     * The docblock of a src/ type named relative to `Middag\WordPress\`, or
     * null when src/ has no such type.
     */
    private function docblockOf(string $relative): ?string
    {
        $path = PortTable::root() . '/src/' . str_replace('\\', '/', $relative) . '.php';
        if (!is_file($path)) {
            return null;
        }

        $parts = explode('\\', $relative);
        preg_match_all(self::DECLARATION, (string) file_get_contents($path), $matches, PREG_SET_ORDER);
        foreach ($matches as $match) {
            if ($match[2] === end($parts)) {
                return $match[1];
            }
        }

        return '';
    }

    /**
     * Every interface the framework declares in a directory named Contract.
     *
     * @return list<string>
     */
    private function frameworkContractInterfaces(): array
    {
        $root = PortTable::root() . '/' . PortTable::FRAMEWORK . '/src';
        $interfaces = [];

        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            if ('php' !== $file->getExtension() || !str_contains($file->getPath() . '/', '/Contract/')) {
                continue;
            }

            $namespace = '';
            $tokens = PhpToken::tokenize((string) file_get_contents($file->getPathname()));
            foreach ($tokens as $i => $token) {
                if ($token->is(T_NAMESPACE)) {
                    $namespace = $this->nextName($tokens, $i) ?? '';
                } elseif ($token->is(T_INTERFACE)) {
                    $name = $this->nextName($tokens, $i);
                    if (null !== $name) {
                        $interfaces[] = ltrim($namespace . '\\' . $name, '\\');
                    }
                }
            }
        }

        sort($interfaces);

        return $interfaces;
    }

    /**
     * @param list<PhpToken> $tokens
     */
    private function nextName(array $tokens, int $index): ?string
    {
        for ($i = $index + 1, $n = \count($tokens); $i < $n; ++$i) {
            if ($tokens[$i]->isIgnorable()) {
                continue;
            }

            return $tokens[$i]->is([T_STRING, T_NAME_QUALIFIED]) ? $tokens[$i]->text : null;
        }

        return null;
    }
}
