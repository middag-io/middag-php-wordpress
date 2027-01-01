<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Database;

use Middag\WordPress\Tests\Integration\Database\Fixture\RenamedCopies;
use Middag\WordPress\Tests\Integration\Http\Client\TestCertificate;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Two plugins that carry their own copy of the library, with the classes
 * renamed: two of this version, and one of this version beside one of
 * 2.0.0-rc.26, in the two orders. Each case is a request of its own, in its own
 * process ({@see Fixture/copies.php}), and the rows are read on another
 * connection.
 *
 * @internal
 */
final class CopiesOfTheLibraryTest extends TestCase
{
    private const string OTHER_FORMAT = 'keeps the transactions of this site in another format. Update the two plugins to their latest versions.';

    private static string $copies = '';

    /** @var list<resource> */
    private array $servers = [];

    /** @var list<string> */
    private array $files = [];

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::$copies = RenamedCopies::write();
    }

    public static function tearDownAfterClass(): void
    {
        RenamedCopies::remove(self::$copies);
        parent::tearDownAfterClass();
    }

    protected function tearDown(): void
    {
        foreach ($this->servers as $server) {
            proc_terminate($server, 9);
            proc_close($server);
        }

        array_map(unlink(...), $this->files);
        parent::tearDown();
    }

    #[Test]
    #[DataProvider('ordersWithAnOlderOne')]
    public function withNothingOpenOnlyTheSecondCannotSaveTogether(string $first, string $second): void
    {
        $seen = $this->request('nothing open', $first, $second);

        self::assertSame('done', $seen['first']);
        self::assertStringContainsString($first === 'Older' ? 'The plugin "second" cannot save together: another active plugin ' . self::OTHER_FORMAT : 'unknown version', $seen['second']);
        self::assertSame(['done', 'done', ['first', 'plain'], ['second']], [$seen['write'], $seen['ddl'], $seen['rows'], $seen['ran']]);
    }

    #[Test]
    #[DataProvider('ordersWithAnOlderOne')]
    public function insideTheOtherAPlainWriteIsAPartOfItAndNothingElseBreaksIt(string $first, string $second): void
    {
        $isNew = $second !== 'Older';
        $seen = $this->request('one inside the other', $first, $second, ['WITH_DDL' => $isNew ? '1' : '0']);

        self::assertNotSame('done', $seen['second']);
        self::assertSame(['done', 'done', [], ['first', 'plain']], [$seen['first'], $seen['write'], $seen['meanwhile'], $seen['rows']]);

        if ($isNew) {
            self::assertStringContainsString('DDL', $seen['ddl']);
            self::assertSame(['first'], $seen['ran'], 'the work of the second one never runs: the end is not seen');
            self::assertCount(1, $seen['log']);
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function ordersWithAnOlderOne(): iterable
    {
        yield 'rc.26 first' => ['Older', 'First'];

        yield 'this version first' => ['First', 'Older'];
    }

    #[Test]
    #[DataProvider('orders')]
    public function whenTheOuterOneFailsNothingOfTheTwoIsSaved(string $first, string $second): void
    {
        $seen = $this->request('the outer one fails', $first, $second);

        self::assertSame(['outer', []], [$seen['first'], $seen['rows']]);

        if ($second !== 'Older') {
            self::assertSame([], $seen['ran']);
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function orders(): iterable
    {
        yield from self::ordersWithAnOlderOne();

        yield from self::ordersOfTwoNewOnes();
    }

    #[Test]
    #[DataProvider('ordersOfTwoNewOnes')]
    public function twoOfThisVersionSaveInOneTransaction(string $first, string $second): void
    {
        $seen = $this->request('one inside the other', $first, $second, ['WITH_DDL' => '1']);

        self::assertSame(['done', 'done', 'done', [], ['first', 'plain', 'second'], ['first', 'second'], []], [$seen['first'], $seen['second'], $seen['write'], $seen['meanwhile'], $seen['rows'], $seen['ran'], $seen['log']]);
        self::assertStringContainsString('DDL', $seen['ddl']);
        self::assertCount(5, $seen['changes']);

        foreach ($seen['changes'] as $way => $refusal) {
            self::assertStringContainsString('a transaction is open', $refusal, $way);
        }

        $seen = $this->request('the inner one fails and it is caught', $first, $second);

        self::assertSame(['done', 'inner', ['first', 'first after'], ['first']], [$seen['first'], $seen['second'], $seen['rows'], $seen['ran']]);
    }

    #[Test]
    #[DataProvider('ordersOfTwoNewOnes')]
    public function anEmailAndACallDoNotLeaveInTheTransactionOfTheOther(string $first, string $second): void
    {
        foreach (['0', '1'] as $late) {
            $mails = $this->file();
            $calls = $this->file();
            $seen = $this->request('what leaves', $first, $second, ['LATE' => $late, 'SMTP_PORT' => $this->mailServer($mails), 'PROXY_HOST' => '127.0.0.1', 'PROXY_PORT' => $this->callServer($calls)]);

            foreach (['first inside its own', 'second inside the other', 'second inside both', 'second after its own'] as $when) {
                foreach (['mail', 'call'] as $what) {
                    self::assertStringContainsString('afterCommit() of the transaction manager, or send a message to a queue in the same database', $seen[$what . ' ' . $when]);
                }
            }

            $left = ['second in afterCommit', 'second at the end'];

            foreach ($left as $when) {
                self::assertSame(['done', 'done'], [$seen['mail ' . $when], $seen['call ' . $when]], $when);
            }

            self::assertSame([false, false], $seen['open']);
            // What the two servers received, and not only what the plugin says.
            preg_match_all('/^Subject: (.+?)\r?$/m', (string) file_get_contents($mails), $subjects);
            self::assertSame($left, $subjects[1]);
            self::assertSame($left, array_map(static fn (string $line): string => rawurldecode(ltrim($line, '/')), file($calls, FILE_IGNORE_NEW_LINES) ?: []));
        }
    }

    #[Test]
    #[DataProvider('ordersOfTwoNewOnes')]
    public function theCacheOfTheOtherIsClearedUnlessTheTransactionWasUndone(string $first, string $second): void
    {
        self::assertSame(['commit', 'unknown'], $this->request('the cache', $first, $second)['cleared']);
    }

    /** @return iterable<string, array{string, string}> */
    public static function ordersOfTwoNewOnes(): iterable
    {
        yield 'one order' => ['First', 'Second'];

        yield 'the other order' => ['Second', 'First'];
    }

    /**
     * @param array<string, string> $environment
     *
     * @return array<string, mixed>
     */
    private function request(string $case, string $first, string $second, array $environment = []): array
    {
        $errors = $this->file();
        $process = proc_open([PHP_BINARY, __DIR__ . '/Fixture/copies.php', self::$copies, $case, $first, $second], [['file', '/dev/null', 'r'], ['pipe', 'w'], ['file', $errors, 'w']], $pipes, null, $environment + getenv());
        self::assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $exit = proc_close($process);
        $lines = explode("\n", trim($output));
        self::assertSame(0, $exit, $output . file_get_contents($errors));

        return json_decode(end($lines), true, 512, JSON_THROW_ON_ERROR);
    }

    private function mailServer(string $kept): string
    {
        $server = proc_open([PHP_BINARY, __DIR__ . '/../Mail/smtp-server.php', $kept], [1 => ['pipe', 'w']], $pipes);
        self::assertIsResource($server);
        $this->servers[] = $server;

        return trim((string) fgets($pipes[1]));
    }

    private function callServer(string $kept): string
    {
        $server = proc_open([PHP_BINARY, __DIR__ . '/Fixture/call-server.php', $kept, TestCertificate::file()], [1 => ['pipe', 'w']], $pipes);
        self::assertIsResource($server);
        $this->servers[] = $server;

        return trim((string) fgets($pipes[1]));
    }

    private function file(): string
    {
        return $this->files[] = (string) tempnam(sys_get_temp_dir(), 'copies');
    }
}
