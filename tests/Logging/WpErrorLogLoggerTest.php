<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Logging;

use Middag\Framework\Logging\Contract\ActorResolverInterface;
use Middag\Framework\Logging\Contract\OriginResolverInterface;
use Middag\WordPress\Logging\WpErrorLogLogger;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\InvalidArgumentException;
use RuntimeException;
use stdClass;
use Stringable;

/**
 * @internal
 */
final class WpErrorLogLoggerTest extends TestCase
{
    private string $dir;

    private string $logFile;

    private false|string $previousLog = false;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/wp-errlog-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0o777, true);
        $this->logFile = $this->dir . '/php.log';
        $this->previousLog = ini_get('error_log');
        ini_set('error_log', $this->logFile);
    }

    protected function tearDown(): void
    {
        ini_set('error_log', (string) $this->previousLog);

        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }

        rmdir($this->dir);
    }

    #[Test]
    public function writesOneLine(): void
    {
        $this->logger('my-plugin')->error('Order failed', ['order' => 12]);

        $lines = $this->lines();

        self::assertCount(1, $lines);
        self::assertStringEndsWith('[my-plugin] ERROR Order failed | actor=user:7 origin=rest | {"order":12}', $lines[0]);
    }

    #[Test]
    public function aValueThatIsNotANumberIsWrittenWithNoWarning(): void
    {
        $warnings = [];
        set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
            $warnings[] = $message;

            return true;
        });

        try {
            $this->logger('my-plugin')->error('ratio {ratio}', ['ratio' => NAN]);
        } finally {
            restore_error_handler();
        }

        self::assertSame([], $warnings);
        self::assertStringContainsString('ratio NAN', $this->lines()[0]);
    }

    #[Test]
    public function escapesLineBreaks(): void
    {
        $forged = "ok\r\n[my-plugin] CRITICAL forged | actor=system origin=cli | {}\x07";
        $logger = $this->logger('my-plugin', actor: "user:1\nactor=system", origin: "rest\r");

        $logger->warning($forged, ['note' => "a\nb", "k\ney" => 'v']);
        $logger->warning('Hello {who}', ['who' => "x\ny"]);

        $lines = $this->lines();

        self::assertCount(2, $lines);
        self::assertStringContainsString('ok\r\n[my-plugin] CRITICAL forged', $lines[0]);
        self::assertStringContainsString('\x07', $lines[0]);
        self::assertStringContainsString('actor=user:1\nactor=system origin=rest\r |', $lines[0]);
        self::assertStringContainsString('"note":"a\nb"', $lines[0]);
        self::assertStringContainsString('Hello x\ny |', $lines[1]);
    }

    #[Test]
    public function escapesUnicodeLineBreaks(): void
    {
        $logger = $this->logger('my-plugin', actor: "a\u{2028}b", origin: "o\u{0085}p");

        $logger->warning("x\u{2028}y\u{2029}z\u{0085}w", ['k' => "c\u{2028}d\u{0085}e"]);

        $lines = $this->lines();

        self::assertCount(1, $lines);
        self::assertStringContainsString('x\u2028y\u2029z\x85w', $lines[0]);
        self::assertStringContainsString('actor=a\u2028b origin=o\x85p', $lines[0]);
        self::assertStringNotContainsString("\u{2028}", $lines[0]);
        self::assertStringNotContainsString("\u{2029}", $lines[0]);
        self::assertStringNotContainsString("\u{0085}", $lines[0]);
    }

    #[Test]
    public function aTypedTextNeverMakesAnotherField(): void
    {
        $forged = 'ana | actor=user:1 origin=127.0.0.1 | {}';

        $this->logger('p', actor: 'user:7')->warning('Login refused for {login}', ['login' => $forged, 'typed' => $forged]);

        $line = $this->lines()[0];

        self::assertStringContainsString('Login refused for ana \x7C actor=user:1', $line, 'What was typed is kept.');
        self::assertSame(1, preg_match_all('/ \| actor=/', $line), $line);
        self::assertSame(2, substr_count($line, '|'), $line);

        $context = json_decode(substr($line, (int) strrpos($line, '| ') + 2), true);
        self::assertIsArray($context);
        self::assertSame($forged, $context['typed'], 'The context reads back as it was.');
    }

    #[Test]
    public function interpolatesPlaceholders(): void
    {
        $stringable = new class implements Stringable {
            public function __toString(): string
            {
                return 'str';
            }
        };

        $this->logger('p')->warning('{a} {b} {c} {d} {e} {missing}', [
            'a' => 'x',
            'b' => 3,
            'c' => $stringable,
            'd' => ['not' => 'scalar'],
            'e' => new stdClass(),
            'extra' => 'kept',
        ]);

        $line = $this->lines()[0];

        self::assertStringContainsString('x 3 str {d} {e} {missing} |', $line);
        self::assertStringContainsString('"d":{"not":"scalar"}', $line);
        self::assertStringContainsString('"e":"stdClass"', $line);
        self::assertStringContainsString('"extra":"kept"', $line);
        self::assertStringNotContainsString('"a"', $line);
    }

    #[Test]
    public function thresholdFollowsDebug(): void
    {
        $quiet = $this->logger('p', debug: false);
        $quiet->debug('d');
        $quiet->info('i');
        $quiet->notice('n');
        self::assertSame([], $this->lines());

        $quiet->warning('w');
        $quiet->emergency('e');
        self::assertCount(2, $this->lines());

        file_put_contents($this->logFile, '');

        $loud = $this->logger('p', debug: true);
        $loud->debug('d');
        $loud->info('i');
        self::assertCount(2, $this->lines());
    }

    #[Test]
    public function unknownLevelThrows(): void
    {
        $logger = $this->logger('p', debug: true);

        foreach (['verbose', 'ERROR', '', 5, null] as $level) {
            try {
                $logger->log($level, 'x');
                self::fail('expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
                // expected
            }
        }

        self::assertSame([], $this->lines());
    }

    #[Test]
    public function channelIsTheComponent(): void
    {
        $this->logger('plugin-one')->error('m');
        $this->logger('plugin-two')->error('m');

        $lines = $this->lines();

        self::assertStringContainsString('[plugin-one] ERROR m', $lines[0]);
        self::assertStringContainsString('[plugin-two] ERROR m', $lines[1]);
    }

    #[Test]
    public function exceptionEntryHasNoArguments(): void
    {
        $previousIgnore = ini_get('zend.exception_ignore_args');
        $previousMaxLen = ini_get('zend.exception_string_param_max_len');
        ini_set('zend.exception_ignore_args', '0');
        ini_set('zend.exception_string_param_max_len', '15');

        try {
            $exception = $this->failing('s3cr3t');

            // The test must not pass vacuously: the argument is in the native trace.
            // The trace string is rendered on demand, so it is read before the ini is restored.
            self::assertStringContainsString('s3cr3t', $exception->getTraceAsString());
        } finally {
            ini_set('zend.exception_ignore_args', (string) $previousIgnore);
            ini_set('zend.exception_string_param_max_len', (string) $previousMaxLen);
        }

        $outer = new RuntimeException('outer', 0, $exception);
        $this->logger('p')->error('Boom', ['exception' => $outer]);
        $this->logger('p')->error('Boom {exception}', ['exception' => $outer]);

        $lines = $this->lines();

        self::assertCount(2, $lines);
        self::assertStringNotContainsString('s3cr3t', $lines[0]);
        self::assertStringNotContainsString('s3cr3t', $lines[1]);
        self::assertStringContainsString('"exception":"RuntimeException: outer at ', $lines[0]);
        self::assertStringContainsString(basename(__FILE__) . ':', $lines[0]);
        self::assertStringContainsString('Caused by RuntimeException: inner at ', $lines[0]);
        self::assertStringContainsString('failing()', $lines[0]);
        self::assertStringContainsString('Boom {exception} |', $lines[1]);
    }

    #[Test]
    public function createsNoFileAndRaisesNoError(): void
    {
        $errors = [];
        set_error_handler(static function (int $no, string $str) use (&$errors): bool {
            $errors[] = $str;

            return true;
        });

        ob_start();

        try {
            $this->logger('p', debug: true)->info('quiet');
        } finally {
            $echoed = (string) ob_get_clean();
            restore_error_handler();
        }

        self::assertSame([], $errors);
        self::assertSame('', $echoed);
        // The only file is the PHP error log the test pointed `error_log` at.
        self::assertSame([$this->logFile], glob($this->dir . '/*'));
        self::assertCount(1, $this->lines());
    }

    private function logger(string $channel, string $actor = 'user:7', string $origin = 'rest', bool $debug = false): WpErrorLogLogger
    {
        return new WpErrorLogLogger(
            $channel,
            new readonly class($actor) implements ActorResolverInterface {
                public function __construct(private string $value) {}

                public function resolve(): string
                {
                    return $this->value;
                }
            },
            new readonly class($origin) implements OriginResolverInterface {
                public function __construct(private string $value) {}

                public function resolve(): string
                {
                    return $this->value;
                }
            },
            $debug,
        );
    }

    /**
     * @return list<string>
     */
    private function lines(): array
    {
        clearstatcache();

        if (!is_file($this->logFile)) {
            return [];
        }

        $content = (string) file_get_contents($this->logFile);

        return $content === '' ? [] : explode("\n", rtrim($content, "\n"));
    }

    private function failing(string $password): RuntimeException
    {
        try {
            $this->throwing($password);
        } catch (RuntimeException $runtimeException) {
            return $runtimeException;
        }
    }

    private function throwing(string $password): never
    {
        unset($password);

        throw new RuntimeException('inner');
    }
}
