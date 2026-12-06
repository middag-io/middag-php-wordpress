<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Runtime;

use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The base of the dump test directories: `MIDDAG_TEST_DUMP_BASE` wins when it
 * is an absolute path under no system temporary directory, and is refused
 * otherwise; releaseBase() leaves a directory the variable names.
 *
 * @internal
 */
#[CoversNothing]
final class DumpTestBaseTest extends TestCase
{
    private false|string $previous = false;

    protected function setUp(): void
    {
        $this->previous = getenv(DumpTestCase::BASE_VARIABLE);
    }

    protected function tearDown(): void
    {
        putenv($this->previous === false ? DumpTestCase::BASE_VARIABLE : DumpTestCase::BASE_VARIABLE . '=' . $this->previous);
    }

    #[Test]
    public function theVariableNamesTheBase(): void
    {
        $base = \dirname(__DIR__, 2) . '/.cache/override-' . bin2hex(random_bytes(4));
        putenv(DumpTestCase::BASE_VARIABLE . '=' . $base . '/');
        mkdir($base, 0o750, true);

        try {
            self::assertSame($base, DumpTestCase::base());
            DumpTestCase::releaseBase();
            self::assertDirectoryExists($base, "a directory the variable names is its owner's and stays");
        } finally {
            @rmdir($base);
        }
    }

    #[Test]
    public function aRelativeOrTemporaryBaseIsRefused(): void
    {
        foreach (['relative/dir', rtrim(sys_get_temp_dir(), '/') . '/middag-base'] as $base) {
            putenv(DumpTestCase::BASE_VARIABLE . '=' . $base);

            try {
                DumpTestCase::base();
                self::fail($base . ' must be refused.');
            } catch (AssertionFailedError $assertionFailedError) {
                self::assertStringContainsString('must be an absolute path under no system temporary directory', $assertionFailedError->getMessage());
            }
        }
    }
}
