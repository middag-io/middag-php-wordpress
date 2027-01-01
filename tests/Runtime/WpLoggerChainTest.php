<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Runtime;

use Closure;
use Middag\Framework\Logging\FailSafeLogger;
use Middag\Framework\Shared\Util\Environment;
use Middag\WordPress\Exception\KernelBootException;
use Middag\WordPress\Logging\WpErrorLogLogger;
use Middag\WordPress\Runtime\WpBootstrap;
use Middag\WordPress\Tests\Runtime\Fixture\DumpKernel;
use Middag\WordPress\Tests\Runtime\Fixture\StaticRecordingLogger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * WP-009 rule 5: the container's `LoggerInterface` is
 * `FailSafeLogger(RedactingLogger(TraceLogger(inner)))`. The inner id is the one a plugin
 * replaces; a plugin that binds `LoggerInterface` itself replaces the inner
 * logger too, and the three decorators stay. `LoggerInterface` is a host entry.
 *
 * @internal
 */
final class WpLoggerChainTest extends DumpTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        StaticRecordingLogger::reset();
    }

    protected function tearDown(): void
    {
        DumpKernel::$change = null;
        StaticRecordingLogger::reset();
        parent::tearDown();
    }

    #[Test]
    public function chainIsFixed(): void
    {
        DumpKernel::init();

        $logger = DumpKernel::get(LoggerInterface::class);

        self::assertInstanceOf(FailSafeLogger::class, $logger, 'the outermost decorator is the fail-safe one');

        // The dumped chain: the redacting decorator over the error_log() sink.
        $files = $this->dumpFiles();
        self::assertCount(1, $files);
        $dump = (string) file_get_contents($files[0]);
        self::assertMatchesRegularExpression('/new \\\Middag\\\Framework\\\Logging\\\FailSafeLogger\(new \\\Middag\\\Framework\\\Logging\\\RedactingLogger\(/', $dump);
        self::assertStringContainsString('\\' . WpErrorLogLogger::class, $dump, 'the default sink is error_log()');
    }

    #[Test]
    public function innerIdIsReplaceable(): void
    {
        DumpKernel::$change = static function (ContainerBuilder $builder): void {
            $builder->register(WpBootstrap::INNER_LOGGER_ID, StaticRecordingLogger::class);
        };
        DumpKernel::init();

        $this->logASecretAndAFailure();
    }

    #[Test]
    public function eachLineSaysTheNumberOfWhoActed(): void
    {
        DumpKernel::$change = static function (ContainerBuilder $builder): void {
            $builder->register(WpBootstrap::INNER_LOGGER_ID, StaticRecordingLogger::class);
        };
        DumpKernel::init();
        $logger = DumpKernel::get(LoggerInterface::class);
        self::assertInstanceOf(LoggerInterface::class, $logger);

        $GLOBALS['__wp_test_user_id'] = 42;

        try {
            $logger->warning('An order was closed.');
        } finally {
            unset($GLOBALS['__wp_test_user_id']);
        }

        $logger->warning('Nobody is signed in.');

        self::assertSame(42, $this->recordOf('An order was closed.')['context']['_trace']['actorId'] ?? null);
        self::assertArrayNotHasKey('actorId', $this->recordOf('Nobody is signed in.')['context']['_trace']);
    }

    #[Test]
    public function theLineOfATestSiteSaysStaging(): void
    {
        $GLOBALS['__wp_test_environment_type'] = 'staging';
        DumpKernel::$change = static function (ContainerBuilder $builder): void {
            $builder->register(WpBootstrap::INNER_LOGGER_ID, StaticRecordingLogger::class);
        };

        try {
            DumpKernel::init();
            $logger = DumpKernel::get(LoggerInterface::class);
            self::assertInstanceOf(LoggerInterface::class, $logger);
            $logger->warning('An order was closed.');
        } finally {
            unset($GLOBALS['__wp_test_environment_type']);
            Environment::reset();
        }

        self::assertSame('staging', $this->recordOf('An order was closed.')['context']['_trace']['environment']);
    }

    #[Test]
    public function aPluginThatBindsLoggerInterfaceReplacesOnlyTheInnerLogger(): void
    {
        DumpKernel::$change = static function (ContainerBuilder $builder): void {
            $builder->register(LoggerInterface::class, StaticRecordingLogger::class);
        };
        DumpKernel::init();

        $this->logASecretAndAFailure();
    }

    #[Test]
    public function aPluginAliasForLoggerInterfaceReplacesOnlyTheInnerLogger(): void
    {
        DumpKernel::$change = static function (ContainerBuilder $builder): void {
            $builder->register('acme.logger', StaticRecordingLogger::class);
            $builder->setAlias(LoggerInterface::class, 'acme.logger');
        };
        DumpKernel::init();

        $this->logASecretAndAFailure();
    }

    /**
     * @param Closure(ContainerBuilder): void $given
     */
    #[Test]
    #[DataProvider('loggersGivenReady')]
    public function aLoggerGivenReadyStopsTheStartAndTheErrorSaysWhatToDo(Closure $given): void
    {
        DumpKernel::$change = $given;
        DumpKernel::init();

        try {
            DumpKernel::container();
            self::fail('The plugin started.');
        } catch (KernelBootException $kernelBootException) {
            self::assertStringContainsString('Register LoggerInterface with a class or with a factory', (string) $kernelBootException->getPrevious()?->getMessage());
        }
    }

    /**
     * @return iterable<string, array{Closure(ContainerBuilder): void}>
     */
    public static function loggersGivenReady(): iterable
    {
        yield 'the service' => [static function (ContainerBuilder $builder): void {
            $builder->register(LoggerInterface::class)->setSynthetic(true)->setPublic(true);
        }];

        yield 'an alias of one' => [static function (ContainerBuilder $builder): void {
            $builder->register('acme.logger')->setSynthetic(true)->setPublic(true);
            $builder->setAlias(LoggerInterface::class, 'acme.logger')->setPublic(true);
        }];

        yield 'the inner logger' => [static function (ContainerBuilder $builder): void {
            $builder->register(WpBootstrap::INNER_LOGGER_ID)->setSynthetic(true)->setPublic(true);
        }];
    }

    /**
     * Through the container's logger, a secret reaches the sink redacted and a
     * failing sink throws nothing: both decorators are in front of it.
     */
    private function logASecretAndAFailure(): void
    {
        $logger = DumpKernel::get(LoggerInterface::class);
        self::assertInstanceOf(LoggerInterface::class, $logger);

        $logger->warning('Login failed.', ['password' => 'hunter2', 'order' => 7]);

        $record = $this->recordOf('Login failed.');
        self::assertSame(7, $record['context']['order']);
        self::assertSame(
            ['requestId' => null, 'version' => '1.2.3', 'environment' => 'prod', 'event' => 'library_message'],
            $record['context']['_trace'] ?? null,
            'each line says the request, the version and the environment',
        );
        self::assertNotSame('hunter2', $record['context']['password'], 'redacted before the sink');

        $before = StaticRecordingLogger::$records;
        StaticRecordingLogger::$fail = true;
        $logger->error('The sink is down and the caller never sees it.');
        self::assertSame($before, StaticRecordingLogger::$records);
    }

    /**
     * The one line that says this. The boot may have written others, such as the
     * mark of a version that started.
     *
     * @return array{level: string, message: string, context: array<string, mixed>}
     */
    private function recordOf(string $message): array
    {
        $found = array_values(array_filter(StaticRecordingLogger::$records, static fn (array $record): bool => $record['message'] === $message));
        self::assertCount(1, $found);

        return $found[0];
    }
}
