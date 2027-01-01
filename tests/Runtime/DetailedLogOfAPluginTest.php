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

use FilesystemIterator;
use Middag\Framework\Logging\Contract\SecretRedactorInterface;
use Middag\Framework\Logging\LoggerFactory;
use Middag\Framework\Logging\Redactor\DefaultSecretRedactor;
use Middag\WordPress\Runtime\WpBootstrap;
use Middag\WordPress\Tests\Runtime\Fixture\DumpKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * The recipe of `UPGRADING.md` for the detailed log of one part.
 *
 * @internal
 */
#[CoversClass(WpBootstrap::class)]
final class DetailedLogOfAPluginTest extends DumpTestCase
{
    protected function tearDown(): void
    {
        DumpKernel::$change = null;
        parent::tearDown();
    }

    #[Test]
    public function aPluginWithNoFactoryOfItsOwnIsToldThatNobodyWrites(): void
    {
        DumpKernel::init();

        self::assertStringContainsString('No line will be written', $this->turnOn());
    }

    #[Test]
    public function theFactoryOfThePluginWritesTheDetailsOnlyWhileTheyAreOnAndHidesItsNames(): void
    {
        $logs = $this->root . '/log';
        DumpKernel::$change = static function (ContainerBuilder $builder) use ($logs): void {
            $builder->register(LoggerFactory::class, LoggerFactory::class)
                ->setAutowired(true)
                ->setArgument('$basePath', $logs)
                ->setPublic(true);
            $builder->register(SecretRedactorInterface::class, DefaultSecretRedactor::class)
                ->setArguments([['member_card']]);
        };
        DumpKernel::init();
        $channels = DumpKernel::get(LoggerFactory::class);
        self::assertInstanceOf(LoggerFactory::class, $channels);

        // The state outlives a test.
        $this->command(['part' => 'orders', '--off' => true]);
        $channels->forChannel('orders', 'sync')->debug('before');
        self::assertStringNotContainsString('No line will be written', $this->turnOn());
        $channels->forChannel('orders', 'sync')->debug('during', ['member_card' => '555-1234']);
        $channels->forChannel('invoices', 'sync')->debug('of another part');

        $written = '';

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($logs, FilesystemIterator::SKIP_DOTS)) as $file) {
            $written .= (string) file_get_contents((string) $file);
        }

        self::assertStringContainsString('during', $written);
        self::assertStringNotContainsString('before', $written);
        self::assertStringNotContainsString('of another part', $written);
        self::assertStringNotContainsString('555-1234', $written);
    }

    private function turnOn(): string
    {
        return $this->command(['part' => 'orders', '--minutes' => '30']);
    }

    /**
     * @param array<string, bool|string> $input
     */
    private function command(array $input): string
    {
        $command = DumpKernel::get('middag.command.log_debug');
        self::assertInstanceOf(Command::class, $command);
        $tester = new CommandTester($command);
        self::assertSame(Command::SUCCESS, $tester->execute($input), $tester->getDisplay());

        return $tester->getDisplay();
    }
}
