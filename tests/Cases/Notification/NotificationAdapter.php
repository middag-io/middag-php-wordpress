<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Cases\Notification;

use LogicException;
use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Runtime\NoAuthenticator;
use Middag\Framework\Tests\Cases\Applications;
use Middag\Framework\Tests\Cases\Mail\SmtpServer;
use Middag\Framework\Tests\Cases\Notification\App\src\Services;
use Psr\Log\AbstractLogger;
use Stringable;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Mime\Email;

/**
 * The safe destination is a setting of the plugin, and what was not sent is
 * read in the log of the library.
 *
 * @internal
 */
final class NotificationAdapter
{
    private ?string $environment = null;

    private ?string $safe = null;

    /** @var list<array<string, mixed>> */
    private array $waiting = [];

    /** @param array<string, mixed> $suite */
    public function __construct(private readonly array $suite, private readonly string $folder) {}

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function environment(array $step): array
    {
        $this->safe = $step['safe']['email'] ?? null;
        $this->environment = isset($step['production']) ? ($step['production'] ? 'production' : 'staging') : null;

        return [];
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function notify(array $step): array
    {
        $this->waiting[] = $step;

        return [];
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function run(array $step): array
    {
        $server = new SmtpServer("{$this->folder}/taken");
        Services::$received = null;
        $log = new class extends AbstractLogger {
            public int $dropped = 0;

            public function log(mixed $level, string|Stringable $message, array $context = []): void
            {
                $this->dropped += $level === 'warning' && str_starts_with((string) $message, 'An e-mail was not sent: the site is marked as') ? 1 : 0;
            }
        };

        $application = Applications::start(
            projectDir: $this->folder,
            debug: false,
            authenticator: NoAuthenticator::None,
            accessDefault: AccessDefault::Public,
            environment: $this->environment,
            trustedHosts: ['^localhost$'],
            mailerDsn: $server->dsn,
            mailSafeAddress: $this->safe,
            rateLimit: null,
            logger: $log,
        );

        $console = $application->console();
        $console->setAutoExit(false);
        $output = new BufferedOutput();
        $console->run(new ArrayInput(['command' => 'services']), $output);
        $mailer = Services::$received->mailer ?? throw new LogicException('The service received nothing: ' . $output->fetch());
        $dropped = [];

        foreach ($this->waiting as $notice) {
            $mailer->send((new Email())->from('hello@product.example')->to($this->suite['people'][$notice['person']]['address'])->subject("{$notice['kind']} {$notice['person']}")->text('Something is new'));

            if ($log->dropped > count($dropped)) {
                // The warning says that the reason is the mark of the site.
                $dropped[] = "email {$notice['kind']} {$notice['person']} not_production";
            }
        }
        $this->waiting = [];
        $taken = $server->taken();
        $sent = array_count_values(array_map(static fn (array $message): string => preg_match('/^Subject: (.+)$/m', $message['data'], $match) === 1 ? trim($match[1]) : '', $taken));

        // What the server took.
        return [
            'sent' => array_map(static fn (string $subject, int $times): string => "email {$subject} {$times}", array_keys($sent), $sent),
            'to' => array_merge(...array_column($taken, 'to')),
            'dropped' => $dropped,
        ];
    }
}
