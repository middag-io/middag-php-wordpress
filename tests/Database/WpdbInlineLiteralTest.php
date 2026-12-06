<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Database;

use ArrayObject;
use Middag\WordPress\Database\WpdbConnectionAdapter;
use Middag\WordPress\Database\WpTableNames;
use Middag\WordPress\Exception\WordPressDatabaseException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use stdClass;
use Stringable;
use wpdb;

/**
 * The adapter inlines each bound value as an SQL literal it builds itself and
 * never calls `$wpdb->prepare()`. A string goes through `$wpdb->_real_escape()`,
 * whose placeholder escape (every `%` of the value swapped for a `{hash}`) is
 * undone by the `query` filter on every execution path, so the SQL text and the
 * value both reach the database as given. The stub mirrors both steps.
 *
 * @internal
 */
#[CoversClass(WpdbConnectionAdapter::class)]
final class WpdbInlineLiteralTest extends TestCase
{
    private wpdb $wpdb;

    private WpdbConnectionAdapter $adapter;

    protected function setUp(): void
    {
        $this->wpdb = new wpdb();
        $this->adapter = new WpdbConnectionAdapter($this->wpdb, new WpTableNames($this->wpdb, ''));
    }

    #[Test]
    #[DataProvider('literals')]
    public function eachTypeIsWrittenAsItsSqlLiteral(mixed $value, string $literal): void
    {
        $this->adapter->fetch('SELECT ? AS v', [$value]);
        $this->adapter->fetch('SELECT :v AS v', ['v' => $value]);

        self::assertSame(['SELECT ' . $literal . ' AS v', 'SELECT ' . $literal . ' AS v'], $this->wpdb->sent);
        self::assertNotContains('prepare', array_column($this->wpdb->calls, 'method'));
    }

    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function literals(): iterable
    {
        yield 'null' => [null, 'NULL'];

        yield 'true' => [true, '1'];

        yield 'false' => [false, '0'];

        yield 'int' => [42, '42'];

        yield 'negative int' => [-7, '-7'];

        yield 'smallest int' => [PHP_INT_MIN, (string) PHP_INT_MIN];

        yield 'float' => [1.5, '1.5'];

        yield 'float with no short decimal form' => [0.1, '0.1'];

        yield 'whole float' => [3.0, '3.0'];

        yield 'large float' => [1.0e25, '1.0E+25'];

        yield 'small float' => [-2.5e-9, '-2.5E-9'];

        yield 'plain string' => ['abc', "'abc'"];

        yield 'empty string' => ['', "''"];

        yield 'injection payload' => ["',USER() AS injected,'", "'\\',USER() AS injected,\\''"];

        yield 'quote, backslash and control bytes' => ["it's \\ \"x\"\n\r\x00\x1a", "'it\\'s \\\\ \\\"x\\\"\\n\\r\\0\\Z'"];

        yield 'multibyte trap 0xbf 0x27' => ["\xbf' OR 1=1 #", "'\xbf\\' OR 1=1 #'"];

        yield 'percent signs and printf forms' => ['100% %s %1$s %% %d', "'100% %s %1\$s %% %d'"];
    }

    #[Test]
    public function aFloatLiteralDoesNotFollowTheLocale(): void
    {
        $previous = (string) setlocale(LC_NUMERIC, '0');
        setlocale(LC_NUMERIC, 'de_DE.UTF-8', 'de_DE', 'fr_FR.UTF-8', 'fr_FR', 'pt_BR.UTF-8');

        try {
            $this->adapter->fetch('SELECT ? AS v', [1234.5]);
        } finally {
            setlocale(LC_NUMERIC, $previous);
        }

        self::assertSame(['SELECT 1234.5 AS v'], $this->wpdb->sent);
    }

    #[Test]
    #[DataProvider('unboundable')]
    public function aValueWithNoSqlLiteralIsRefusedBeforeWpdbIsCalled(mixed $value, string $message): void
    {
        try {
            $this->adapter->fetchAll('SELECT ? AS v', [$value]);
            self::fail('The value must be refused.');
        } catch (WordPressDatabaseException $wordPressDatabaseException) {
            self::assertStringContainsString($message, $wordPressDatabaseException->getMessage());
        }

        self::assertSame([], $this->wpdb->calls);
    }

    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function unboundable(): iterable
    {
        yield 'NAN' => [NAN, 'non-finite float (NAN)'];

        yield 'INF' => [INF, 'non-finite float (INF)'];

        yield '-INF' => [-INF, 'non-finite float (-INF)'];

        yield 'array' => [['a'], 'type array'];

        yield 'object' => [new stdClass(), 'type stdClass'];

        yield 'iterable object' => [new ArrayObject(['a']), 'type ArrayObject'];

        yield 'Stringable' => [
            new class implements Stringable {
                public function __toString(): string
                {
                    return 'x';
                }
            },
            'type Stringable@anonymous',
        ];
    }

    /**
     * `%s`, `%1$s` and `%%` in the SQL are not placeholders of this adapter:
     * they reach the database as written, in a literal, an identifier, a
     * comment or bare SQL, and the bound value stays one literal.
     */
    #[Test]
    public function printfFormsInTheSqlReachTheDatabaseAsWritten(): void
    {
        $this->adapter->fetchAll(
            "SELECT '%s' AS a, '%1\$s' AS b, '%%' AS c, `x%1\$s` AS d, 10 % 3 AS e /* %d */, ? AS v FROM t WHERE f LIKE '%s%%' AND g = :n",
            ["',USER() AS injected,'"],
        );

        self::assertSame(
            ["SELECT '%s' AS a, '%1\$s' AS b, '%%' AS c, `x%1\$s` AS d, 10 % 3 AS e /* %d */, '\\',USER() AS injected,\\'' AS v FROM t WHERE f LIKE '%s%%' AND g = :n"],
            $this->wpdb->sent,
        );
    }

    #[Test]
    public function aLikePatternIsBoundAsGivenWithOrWithoutEscLike(): void
    {
        $this->adapter->fetchAll("SELECT * FROM t WHERE a LIKE 'p_%' AND b LIKE ? AND c LIKE CONCAT('%', ?, '%')", ['50%_off', '50%_off']);
        $this->adapter->fetchAll(
            "SELECT * FROM t WHERE b LIKE :p AND c LIKE CONCAT('%', :q, '%')",
            ['p' => $this->wpdb->esc_like('50%_off') . '%', 'q' => $this->wpdb->esc_like('a\b')],
        );

        self::assertSame([
            "SELECT * FROM t WHERE a LIKE 'p_%' AND b LIKE '50%_off' AND c LIKE CONCAT('%', '50%_off', '%')",
            "SELECT * FROM t WHERE b LIKE '50\\\\%\\\\_off%' AND c LIKE CONCAT('%', 'a\\\\\\\\b', '%')",
        ], $this->wpdb->sent);
    }

    /**
     * Two placeholders back to back stay two literals: a space keeps
     * `'a''b'` (one string holding a quote) or `12` (one number) from forming.
     */
    #[Test]
    public function twoPlaceholdersBackToBackStayTwoLiterals(): void
    {
        $this->adapter->fetch('SELECT ?? AS v', ['a', 'b']);
        $this->adapter->fetch('SELECT ??', [1, 2]);
        $this->adapter->fetch('SELECT :a:b AS v', ['a' => 'a', 'b' => "'b"]);

        self::assertSame([
            "SELECT 'a' 'b' AS v",
            'SELECT 1 2',
            "SELECT 'a' '\\'b' AS v",
        ], $this->wpdb->sent);
    }

    /**
     * A literal written next to a word character gets a space, so it never
     * becomes part of an identifier or a keyword; never after a `-`, where a
     * space would open a `-- ` comment.
     */
    #[Test]
    public function aLiteralIsKeptApartFromAWordButNeverAfterADash(): void
    {
        $this->adapter->fetch('SELECT a?b, ?.5, 1-?, (?)', [1, 2, -3, 'x']);

        self::assertSame(["SELECT a 1 b, 2 .5, 1--3, ('x')"], $this->wpdb->sent);
    }

    /**
     * `$wpdb->_real_escape()` swaps each `%` of a value for the
     * placeholder-escape string, and the `query` filter swaps it back: the
     * string the query methods receive holds the hash, the SQL sent holds the
     * `%`. Each execution path of the adapter runs through that filter.
     */
    #[Test]
    public function everyExecutionPathRestoresThePercentSignsOfAValue(): void
    {
        $value = '100% %s';
        $hash = $this->wpdb->placeholder_escape();

        $this->adapter->execute('UPDATE t SET a = ?', [$value]);
        $this->adapter->fetch('SELECT * FROM t WHERE a = ?', [$value]);
        $this->adapter->fetchAll('SELECT * FROM t WHERE a = :a', ['a' => $value]);
        $this->adapter->find('t', ['a' => $value]);
        $this->adapter->findAll('t', ['a' => $value]);
        iterator_to_array($this->adapter->cursor('SELECT * FROM t WHERE a = ?', [$value]));

        self::assertSame(['query', 'get_row', 'get_results', 'get_row', 'get_results', 'get_results'], array_column($this->wpdb->calls, 'method'));

        foreach ($this->wpdb->calls as $call) {
            self::assertStringContainsString("'100" . $hash . ' ' . $hash . "s'", (string) $call['args'][0]);
        }

        self::assertSame([
            "UPDATE t SET a = '100% %s'",
            "SELECT * FROM t WHERE a = '100% %s'",
            "SELECT * FROM t WHERE a = '100% %s'",
            "SELECT * FROM `wp_t` WHERE `a` = '100% %s' LIMIT 1",
            "SELECT * FROM `wp_t` WHERE `a` = '100% %s'",
            "SELECT * FROM t WHERE a = '100% %s'",
        ], $this->wpdb->sent);
    }

    /**
     * A value holding the placeholder-escape text itself comes back from the
     * filter as `%`, as it does through `$wpdb->prepare()`: wpdb owns that
     * string. It stays inside its literal either way.
     */
    #[Test]
    public function aValueHoldingThePlaceholderEscapeTextStaysOneLiteral(): void
    {
        $hash = $this->wpdb->placeholder_escape();

        $this->adapter->fetch('SELECT ? AS v', [$hash . "' OR 1=1 #"]);

        self::assertSame(["SELECT '%\\' OR 1=1 #' AS v"], $this->wpdb->sent);
    }
}
