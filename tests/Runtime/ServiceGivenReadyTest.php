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

use Middag\Framework\Http\Client\OutsideTransactionHttpClient;
use Middag\Framework\Mail\Transport\OutsideTransactionTransport;
use Middag\WordPress\Exception\KernelBootException;
use Middag\WordPress\Mail\WpSafeDestinationTransport;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Tests\Runtime\Fixture\ReadyServiceKernel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\Mailer\Transport\NullTransport;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use wpdb;

/**
 * The transport and the client of a plugin are protected, so a plugin registers
 * them, and does not give them ready to the container after the start.
 *
 * @internal
 */
final class ServiceGivenReadyTest extends TestCase
{
    protected function setUp(): void
    {
        $this->clean();
        $GLOBALS['wpdb'] = new wpdb();
        $GLOBALS['__wp_test_options'] = ['home' => 'https://site.test', 'siteurl' => 'https://site.test'];
    }

    protected function tearDown(): void
    {
        $this->clean();
    }

    /** @param class-string $around */
    #[Test]
    #[DataProvider('protectedServices')]
    public function oneThatIsGivenReadyStopsTheStartAndTheErrorSaysWhatToDo(string $id, string $around): void
    {
        ReadyServiceKernel::$services = static function (ContainerBuilder $builder) use ($id): void {
            $builder->register($id)->setSynthetic(true)->setPublic(true);
        };

        $this->assertStopped(sprintf('The service "%s" is synthetic', $id), $around);
    }

    /** @param class-string $around */
    #[Test]
    #[DataProvider('protectedServices')]
    public function anAliasOfOneStopsItToo(string $id, string $around): void
    {
        ReadyServiceKernel::$services = static function (ContainerBuilder $builder) use ($id): void {
            $builder->register('app.ready')->setSynthetic(true)->setPublic(true);
            $builder->setAlias($id, 'app.ready')->setPublic(true);
        };

        $this->assertStopped(sprintf('The service "%s", an alias of "app.ready", is synthetic', $id), $around);
    }

    /**
     * @param class-string $around
     * @param class-string $class
     * @param class-string $outside
     */
    #[Test]
    #[DataProvider('protectedServices')]
    public function aClassIsProtected(string $id, string $around, string $class, string $outside): void
    {
        ReadyServiceKernel::$services = static function (ContainerBuilder $builder) use ($id, $class): void {
            $builder->register($id, $class)->setPublic(true);
        };
        ReadyServiceKernel::init();

        self::assertInstanceOf($outside, ReadyServiceKernel::get($id));
    }

    /** @return iterable<string, array{class-string, class-string, class-string, class-string}> the service, one that goes around it, a class of it, and the outermost one */
    public static function protectedServices(): iterable
    {
        yield 'HTTP client' => [HttpClientInterface::class, OutsideTransactionHttpClient::class, MockHttpClient::class, OutsideTransactionHttpClient::class];

        yield 'mail transport' => [TransportInterface::class, WpSafeDestinationTransport::class, NullTransport::class, OutsideTransactionTransport::class];
    }

    private function assertStopped(string $told, string $around): void
    {
        ReadyServiceKernel::init();

        try {
            ReadyServiceKernel::container();
            self::fail('The plugin started.');
        } catch (KernelBootException $kernelBootException) {
            $message = (string) $kernelBootException->getPrevious()?->getMessage();
            self::assertStringContainsString($told, $message);
            self::assertStringContainsString($around, $message);
            self::assertStringContainsString('Register a definition with a class or with a factory', $message);
        }
    }

    private function clean(): void
    {
        WpKernel::resetAll();
        ReadyServiceKernel::$services = null;
        unset($GLOBALS['wpdb'], $GLOBALS['__wp_test_options'], $GLOBALS['__wp_test_actions'], $GLOBALS['__wp_test_filters']);
    }
}
