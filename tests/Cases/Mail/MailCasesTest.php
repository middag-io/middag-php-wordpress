<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Cases\Mail;

use Middag\Framework\Tests\Cases\CaseSet;
use Middag\Framework\Tests\Cases\Known;
use Middag\Framework\Tests\Cases\Mail\MailAdapter;
use Middag\Framework\Tests\Cases\Outcome;
use Middag\Framework\Tests\Cases\TemporaryProject;
use Middag\WordPress\Tests\Cases\Host\FrameworkCases;
use Middag\WordPress\Tests\Cases\Host\WordPressTestCase;
use PHPUnit\Framework\Attributes\Test;

/** @internal */
final class MailCasesTest extends WordPressTestCase
{
    private ?TemporaryProject $project = null;

    protected function tearDown(): void
    {
        $this->project?->remove();
        parent::tearDown();
    }

    /** What m16 says of the log, in a failure. */
    #[Test]
    public function aFailureHasNeitherTheAddressNorTheSubject(): void
    {
        foreach ([['to' => ['nobody@school.example']], ['server' => 'down'], ['server' => 'silent']] as $change) {
            $failed = $this->send($change);

            self::assertStringNotContainsString('school.example', $failed['text']);
            self::assertStringNotContainsString('Your receipt', $failed['text']);
        }
    }

    protected static function set(): string
    {
        return 'mail';
    }

    protected static function known(): array
    {
        return [
            'm03' => new Known(Outcome::Fails, 'A server that did not answer is the same exception as one that was not there. WordPress writes the `Message-ID` of each message itself. Its mailer keeps the connection that broke, so the next message of the same process fails too, and the one after that goes.', [1 => ['outcome', 'message_id'], 2 => ['outcome', 'message_id']]),
            'm11' => new Known(Outcome::NotHere, 'WordPress and its mailer have no limit of files. What `wp_mail()` cannot do is refused before, such as an inline part or two files with one name.', [1 => ['error', 'sent']]),
            'm17' => new Known(Outcome::NotHere, 'WordPress has no switch of the mail to look at. A plugin that stops it with `pre_wp_mail` answers yes or no by itself, and the library passes it on: with a yes, who sent hears that it was taken.', [1 => ['outcome', 'code', 'again', 'refused']]),
        ];
    }

    protected function adapter(array $suite, array $case, string $path): object
    {
        $this->project = TemporaryProject::from(FrameworkCases::folder() . '/Mail/App');

        return self::told(new MailAdapter($suite, $this->project->directory));
    }

    /**
     * The library has one error for every message that `wp_mail()` did not send:
     * it says who was refused, and who may have received it. With nobody refused
     * the outcome is the one of a server that failed.
     */
    private static function told(MailAdapter $adapter): object
    {
        return new readonly class($adapter) {
            public function __construct(private MailAdapter $adapter) {}

            /**
             * @param array<string, mixed> $step
             *
             * @return array<string, mixed>
             */
            public function send(array $step): array
            {
                $end = $this->adapter->send($step);

                if (str_contains($end['text'] ?? '', 'refuses a CR or LF')) {
                    return ['error' => 'line_break'] + $end;
                }

                return ($end['outcome'] ?? null) === 'refused' && $end['refused'] === [] ? ['outcome' => 'failed', 'again' => true] + $end : $end;
            }
        };
    }

    /**
     * @param array<string, mixed> $change
     *
     * @return array<string, mixed>
     */
    private function send(array $change): array
    {
        $this->project ??= TemporaryProject::from(FrameworkCases::folder() . '/Mail/App');

        return self::told(new MailAdapter(CaseSet::named('mail')->suite, $this->project->directory))
            ->send($change + ['id' => 'receipt-1', 'to' => ['ana@school.example'], 'subject' => 'Your receipt', 'text' => 'Thank you']);
    }
}
