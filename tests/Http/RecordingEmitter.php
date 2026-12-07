<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Http;

use Closure;
use Middag\Framework\Kernel\Container\HostVisibilityPass;
use Middag\WordPress\Http\Emission\SapiInterface;
use Middag\WordPress\Http\WpResponseEmitter;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Throwable;

/**
 * The SAPI side of a {@see WpResponseEmitter} in a test: records the status
 * and the header lines PHP would send (it ignores `header()` under the CLI),
 * and collects the body the emitter writes through {@see capture()}.
 * {@see end()} stands in for the `exit` that ends a request.
 */
final class RecordingEmitter implements SapiInterface
{
    public ?int $status = null;

    /** @var array<string, list<string>> */
    public array $headers = [];

    public string $body = '';

    /** @var list<string> */
    public array $statusLines = [];

    /** Where headers "left", or null while they can still be sent. */
    public ?string $sentAt = null;

    /**
     * What left in which order across the recorders and the end of the
     * request: `emit`, `end`, and `terminate` from the kernel's recorder.
     *
     * @var list<string>
     */
    public static array $events = [];

    /** When set, the next status line throws it, as a failing SAPI would. */
    public static ?Throwable $failure = null;

    /** @var list<int> the status code passed with each header line */
    public array $headerCodes = [];

    public function headersSentAt(): ?string
    {
        return $this->sentAt;
    }

    public function statusLine(string $line, int $code): void
    {
        self::$events[] = 'emit';

        if (self::$failure instanceof Throwable) {
            $failure = self::$failure;
            self::$failure = null;

            throw $failure;
        }

        $this->status = $code;
        $this->statusLines[] = $line;
    }

    public function header(string $line, bool $replace, int $code = 0): void
    {
        [$name, $value] = array_map(trim(...), explode(':', $line, 2)) + [1 => ''];

        if ($replace) {
            foreach (array_keys($this->headers) as $known) {
                if (strcasecmp($known, $name) === 0) {
                    unset($this->headers[$known]);
                }
            }
        }

        $this->headers[$name][] = $value;
        $this->headerCodes[] = $code;
    }

    public function remove(string $name): void
    {
        foreach (array_keys($this->headers) as $known) {
            if (strcasecmp($known, $name) === 0) {
                unset($this->headers[$known]);
            }
        }
    }

    /**
     * Run `$run` and add what it writes to {@see $body}, also when it ends
     * the request.
     */
    public function capture(Closure $run): void
    {
        ob_start();

        try {
            $run();
        } finally {
            $this->body .= (string) ob_get_clean();
        }
    }

    /**
     * A real emitter over this recorder.
     */
    public function emitter(?LoggerInterface $logger = null, bool $inAdminShell = false): WpResponseEmitter
    {
        return new WpResponseEmitter($logger, $inAdminShell, $this);
    }

    /**
     * The end of the request in a test.
     */
    public static function end(): never
    {
        self::$events[] = 'end';

        throw new TerminateSignal();
    }

    /**
     * @return Closure(): never
     */
    public static function endClosure(): Closure
    {
        return self::end(...);
    }

    /**
     * Route an entry's emitter and its end of request to a recorder service
     * `$recorderId`.
     */
    public static function wire(ContainerBuilder $builder, string $entryId, int $emitterArgument, int $endArgument, string $recorderId): void
    {
        self::$events = [];
        self::$failure = null;
        $builder->register($recorderId, self::class)->addTag(HostVisibilityPass::HOST_ENTRY_TAG);
        $builder->getDefinition($entryId)
            ->replaceArgument($emitterArgument, (new Definition(WpResponseEmitter::class))->setArguments([new Reference(LoggerInterface::class, ContainerInterface::NULL_ON_INVALID_REFERENCE), false, new Reference($recorderId)]))
            ->setArgument($endArgument, (new Definition(Closure::class))->setFactory([self::class, 'endClosure']));
    }
}
