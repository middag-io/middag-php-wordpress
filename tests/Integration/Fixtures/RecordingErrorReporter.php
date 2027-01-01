<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Fixtures;

use Middag\Framework\Observability\Contract\ErrorReporterInterface;
use Throwable;

/**
 * Keeps in an option what a tool would receive, so a test reads it also when the
 * error was in another process.
 *
 * @internal
 */
final class RecordingErrorReporter implements ErrorReporterInterface
{
    public const string OPTION = 'middag_it_reported';

    public function report(Throwable $throwable, array $context = []): void
    {
        update_option(self::OPTION, [...self::all(), [$throwable::class, $throwable->getMessage(), $context['error'] ?? null]], false);
    }

    /**
     * What was reported since the last call.
     *
     * @return list<array{string, string, array<string, mixed>}>
     */
    public static function take(): array
    {
        $reports = self::all();
        delete_option(self::OPTION);

        return $reports;
    }

    /**
     * @return list<array{string, string, array<string, mixed>}>
     */
    private static function all(): array
    {
        global $wpdb;

        return array_values((array) maybe_unserialize($wpdb->get_var($wpdb->prepare('SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, self::OPTION)) ?? []));
    }
}
