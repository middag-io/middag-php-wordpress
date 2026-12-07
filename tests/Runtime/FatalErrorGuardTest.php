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

use Middag\Framework\Kernel\ShutdownCleanup;
use Middag\WordPress\Runtime\FatalErrorGuard;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Tests\Http\RecordingEmitter;
use Middag\WordPress\Tests\Runtime\Fixture\StaticRecordingLogger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * WP-009 rule 16: only the serving plugin's main request registers the
 * framework's shutdown cleanup and the fatal error guard, once per process.
 * With WordPress's fatal handler enabled the guard only logs, so one body
 * leaves; with it disabled the guard answers the framework's 500, and the
 * detail follows the display of errors read at shutdown.
 *
 * @internal
 */
#[CoversClass(FatalErrorGuard::class)]
#[CoversClass(WpKernel::class)]
final class FatalErrorGuardTest extends TestCase
{
    private const array FATAL = ['type' => E_ERROR, 'message' => 'Allowed memory size exhausted', 'file' => '/srv/plugins/acme/src/Report.php', 'line' => 42];

    /** @var list<string> who registered a shutdown callback */
    private array $registered = [];

    protected function setUp(): void
    {
        WpKernel::resetAll();
        StaticRecordingLogger::reset();
        $this->registered = [];
    }

    protected function tearDown(): void
    {
        WpKernel::resetAll();
        StaticRecordingLogger::reset();
        unset($GLOBALS['__wp_test_fatal_handler']);
    }

    #[Test]
    public function twoPluginsRegisterOneShutdownGuard(): void
    {
        $acme = $this->guard('acme');
        $other = $this->guard('other');

        $acme->onKernelRequest($this->event(HttpKernelInterface::MAIN_REQUEST));
        $other->onKernelRequest($this->event(HttpKernelInterface::MAIN_REQUEST));
        $acme->onKernelRequest($this->event(HttpKernelInterface::MAIN_REQUEST));

        self::assertSame(['acme'], $this->registered, 'one guard per process, by the first main request');
    }

    #[Test]
    public function aPluginThatIsNotTheServingOneDoesNotRegisterIt(): void
    {
        // A guest plugin's handling is a sub-request of its own kernel (WP-011).
        $this->guard('guest')->onKernelRequest($this->event(HttpKernelInterface::SUB_REQUEST));

        self::assertSame([], $this->registered);
        self::assertTrue(WpKernel::claimShutdownGuard(), 'the guard of the process is still free for the serving plugin');
    }

    #[Test]
    public function wordPressOwnsTheBodyWhenItsHandlerIsEnabled(): void
    {
        $sapi = new RecordingEmitter();
        $GLOBALS['__wp_test_fatal_handler'] = true;

        $body = $this->shutdown($sapi);

        self::assertSame('', $body, "WordPress's recovery mode writes the one body");
        self::assertNull($sapi->status);
        self::assertCount(1, StaticRecordingLogger::$records, 'the framework still logs its line with the reference');
        self::assertSame('critical', StaticRecordingLogger::$records[0]['level']);
        self::assertMatchesRegularExpression('/^[0-9A-F]{8}$/', (string) StaticRecordingLogger::$records[0]['context']['code']);

        // With WordPress's handler off, the framework's envelope leaves.
        StaticRecordingLogger::reset();
        $GLOBALS['__wp_test_fatal_handler'] = false;
        $body = $this->shutdown($sapi, ['HTTP_ACCEPT' => 'application/json']);
        $json = json_decode($body, true);

        self::assertSame(500, $sapi->status);
        self::assertIsArray($json);
        self::assertSame(['success' => false, 'error' => 'server_error', 'message' => 'Server Error', 'reference' => StaticRecordingLogger::$records[0]['context']['code']], $json, 'no detail with the display off');
        self::assertStringContainsString('no-store', implode(',', $sapi->headers['Cache-Control'] ?? []));
    }

    #[Test]
    public function nothingIsWrittenOnceHeadersAreSentOrForANonFatalError(): void
    {
        $sapi = new RecordingEmitter();
        $GLOBALS['__wp_test_fatal_handler'] = false;

        $this->guard('acme', $sapi)->handleShutdown(['type' => E_WARNING, 'message' => 'x', 'file' => 'f', 'line' => 1]);
        self::assertSame([], StaticRecordingLogger::$records, 'a warning is not a fatal');

        $sapi->sentAt = '/srv/wp/wp-includes/template.php:810';
        $body = $this->shutdown($sapi);
        self::assertSame('', $body);
        self::assertNull($sapi->status);
        self::assertCount(1, StaticRecordingLogger::$records, 'logged even when nothing can be written');
    }

    #[Test]
    public function theStackTraceOfAnUncaughtFatalIsNotLogged(): void
    {
        $GLOBALS['__wp_test_fatal_handler'] = true;
        $error = ['message' => "Uncaught RuntimeException: boom in /srv/a.php:3\nStack trace:\n#0 /srv/a.php(9): charge('4111111111111111')\n#1 {main}"] + self::FATAL;

        $this->guard('acme', new RecordingEmitter())->handleShutdown($error);

        self::assertSame('Uncaught RuntimeException: boom in /srv/a.php:3', StaticRecordingLogger::$records[0]['context']['message']);
    }

    #[Test]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function theDetailFollowsTheDisplayReadAtShutdown(): void
    {
        \define('WP_DEBUG', true);
        \define('WP_DEBUG_DISPLAY', true);
        $sapi = new RecordingEmitter();
        $GLOBALS['__wp_test_fatal_handler'] = false;

        $json = json_decode($this->shutdown($sapi, ['HTTP_ACCEPT' => 'application/json']), true);

        self::assertIsArray($json);
        self::assertSame(['message' => self::FATAL['message'], 'file' => self::FATAL['file'] . ':42'], $json['debug'] ?? null);
    }

    /**
     * @param array<string, mixed> $server
     */
    private function shutdown(RecordingEmitter $sapi, array $server = []): string
    {
        ob_start();

        try {
            $this->guard('acme', $sapi)->handleShutdown(self::FATAL, $server);
        } finally {
            $body = (string) ob_get_clean();
        }

        return $body;
    }

    private function guard(string $plugin, ?RecordingEmitter $sapi = null): FatalErrorGuard
    {
        $logger = new StaticRecordingLogger();

        return new FatalErrorGuard($logger, new ShutdownCleanup($logger), null, function () use ($plugin): void {
            $this->registered[] = $plugin;
        }, $sapi);
    }

    private function event(int $type): RequestEvent
    {
        $kernel = new class implements HttpKernelInterface {
            public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = true): Response
            {
                return new Response();
            }
        };

        return new RequestEvent($kernel, Request::create('/'), $type);
    }
}
