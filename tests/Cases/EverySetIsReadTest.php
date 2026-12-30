<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Cases;

use Middag\Framework\Tests\Cases\CaseSet;
use Middag\Framework\Tests\Cases\CaseTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * A set that a new version of `middag-io/test-cases` brings does not go unseen, and
 * no list of a set speaks of a case, a step or a field that the package does not have.
 *
 * @internal
 */
final class EverySetIsReadTest extends TestCase
{
    /** Of WordPress: who has which role, the password and the limit of tries. The framework answers the last two with no host. */
    private const array ELSEWHERE = ['grants', 'password-hashing', 'rate-limit'];

    #[Test]
    public function eachFileOfThePackageHasItsTests(): void
    {
        $sets = array_map(static fn (string $file): string => basename($file, '-cases.json'), glob(CaseSet::folder() . '/*-cases.json') ?: []);
        $read = array_filter($sets, static fn (string $set): bool => is_file(self::fileOf($set)));

        self::assertNotSame([], $read);
        self::assertSame(self::ELSEWHERE, array_values(array_diff($sets, $read)));
    }

    /** `composer test:cases` runs what is in its configuration, and a folder that is not there would not run. */
    #[Test]
    public function eachSetIsInTheConfiguration(): void
    {
        $suites = [];

        foreach (simplexml_load_file(__DIR__ . '/phpunit.xml')->xpath('//testsuite[directory]') as $suite) {
            $suites[(string) $suite['name']] = (string) $suite->directory;
        }

        $sets = [];

        foreach (self::sets() as [$test]) {
            $sets[$test::lists()['set']] = basename(dirname((string) (new ReflectionClass($test))->getFileName()));
        }

        ksort($suites);
        ksort($sets);

        self::assertSame($sets, $suites);
    }

    /** @param class-string<CaseTestCase> $test */
    #[Test]
    #[DataProvider('sets')]
    public function theListsSpeakOfWhatThePackageHas(string $test): void
    {
        ['set' => $set, 'paths' => $paths, 'known' => $known, 'elsewhere' => $elsewhere] = $test::lists();
        $cases = CaseSet::named($set)->cases();

        self::assertFileExists(self::fileOf($set));

        foreach ($elsewhere as $id => $steps) {
            self::assertArrayHasKey($id, $cases, "elsewhere() of {$set}");
            self::assertSame([], array_diff($steps, array_keys(CaseTestCase::stepsOf($cases[$id]))), "The steps of {$id} in elsewhere() of {$set}.");
            self::assertNotCount(count(CaseTestCase::stepsOf($cases[$id])), $steps, "{$id} in elsewhere() of {$set} runs no step: write it with an empty list.");
        }

        foreach ($known as $key => $entry) {
            [$id, $path] = [...explode(' ', $key, 2), ''];

            self::assertArrayHasKey($id, $cases, "known() of {$set}");
            self::assertTrue($path === '' || in_array($path, $paths, true), "known() of {$set} speaks of a path that is not there: {$key}.");
            self::assertNotSame([], [...$entry->differs, ...$entry->notRun], "{$key} in known() of {$set} does not say where it differs.");

            $steps = CaseTestCase::stepsOf($cases[$id]);

            self::assertSame([], array_diff($entry->notRun, array_keys($steps)), "The steps that nobody runs of {$key}, in known() of {$set}.");
            self::assertSame([], array_intersect($entry->notRun, array_keys($entry->differs)), "A step of {$key}, in known() of {$set}, differs and does not run.");

            foreach ($entry->differs as $step => $fields) {
                self::assertArrayHasKey($step, $steps, "The steps of {$key}, in known() of {$set}.");
                self::assertNotSame([], $fields, "Step {$step} of {$key}, in known() of {$set}, names no field.");
                self::assertSame([], array_diff($fields, array_keys($steps[$step]['expect'] ?? [])), "The fields of step {$step} of {$key}, in known() of {$set}.");
            }
        }
    }

    /** @param class-string<CaseTestCase> $test */
    #[Test]
    #[DataProvider('sets')]
    public function theBreaksChangeThisLibraryAndNameWhatIsThere(string $test): void
    {
        $file = dirname((string) (new ReflectionClass($test))->getFileName()) . '/breaks.php';
        $cases = CaseSet::named($test::lists()['set'])->cases();

        self::assertNotSame([], $cases);

        foreach (is_file($file) ? require $file : [] as $name => $changes) {
            foreach ($changes['by'] ?? [] as $by) {
                self::assertTrue(isset($cases[$by]) || method_exists($test, $by), "{$name} speaks of {$by}, which is not there.");
            }
            unset($changes['by']);
            self::assertNotSame([], $changes, $name);

            foreach ($changes as [$path, $from]) {
                self::assertStringStartsWith('src/', $path, $name);
                self::assertSame(1, substr_count((string) file_get_contents(dirname(__DIR__, 2) . "/{$path}"), $from), "{$name} does not apply to {$path}.");
            }
        }
    }

    /** @return iterable<string, array{class-string<CaseTestCase>}> */
    public static function sets(): iterable
    {
        foreach (glob(__DIR__ . '/*/*CasesTest.php') ?: [] as $file) {
            $test = __NAMESPACE__ . '\\' . basename(dirname($file)) . '\\' . basename($file, '.php');

            if (is_subclass_of($test, CaseTestCase::class)) {
                yield basename($file, 'CasesTest.php') => [$test];
            }
        }
    }

    private static function fileOf(string $set): string
    {
        $name = str_replace('-', '', ucwords($set, '-'));

        return __DIR__ . "/{$name}/{$name}CasesTest.php";
    }
}
