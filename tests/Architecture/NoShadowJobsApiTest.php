<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Architecture;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * WP-010, rules 32 and 33: the adapter has no jobs API beside the bus, and
 * only `Support\ActionSchedulerSupport` calls the `as_*` functions.
 *
 * @internal
 */
#[CoversNothing] // Runs no line of src/: it reads source, reflection or documents.
final class NoShadowJobsApiTest extends TestCase
{
    #[Test]
    public function noJobSchedulerTypesExist(): void
    {
        foreach (['Cron\JobScheduler', 'Cron\Contract\JobSchedulerInterface', 'Cron\ActionSchedulerDriver', 'Cron\WpCronDriver', 'Cron\CronHandler'] as $type) {
            self::assertFalse(class_exists('Middag\WordPress\\' . $type) || interface_exists('Middag\WordPress\\' . $type), $type . ' must not exist');
            self::assertFileDoesNotExist(\dirname(__DIR__, 2) . '/src/' . str_replace('\\', '/', $type) . '.php');
        }

        foreach (SourceTokens::all() as $file => $tokens) {
            foreach ($tokens as $token) {
                if ($token->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED]) && preg_match('/\b(JobScheduler|JobSchedulerInterface|ActionSchedulerDriver|WpCronDriver|CronHandler)$/', $token->text) === 1) {
                    self::fail($file . ':' . $token->line . ' names ' . $token->text);
                }
            }
        }
    }

    #[Test]
    public function asFunctionsAreCalledOnlyThroughTheSupportClass(): void
    {
        $calls = [];

        foreach (SourceTokens::all() as $file => $tokens) {
            if ($file === 'Support/ActionSchedulerSupport.php') {
                continue;
            }

            foreach ($tokens as $i => $token) {
                $name = ltrim($token->text, '\\');

                if ($token->is([T_STRING, T_NAME_FULLY_QUALIFIED]) && str_starts_with($name, 'as_') && SourceTokens::next($tokens, $i)?->text === '(') {
                    $calls[] = $file . ':' . $token->line . ' ' . $name;
                }

                if ($token->is([T_CONSTANT_ENCAPSED_STRING]) && preg_match("/^['\"]as_[a-z_]+['\"]$/", $token->text) === 1 && $file !== 'Bus/ActionSchedulerRequirement.php') {
                    $calls[] = $file . ':' . $token->line . ' ' . $token->text;
                }
            }
        }

        self::assertSame([], $calls);
    }
}
