<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Bus\Fixture;

use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

/**
 * Records `value => user id` for each run; a `fail` command throws the first
 * time its value runs, so a retry from the failure transport succeeds, and
 * every time when its value starts with `always`.
 *
 * @internal
 */
#[AsMessageHandler]
final class UserProbeHandler
{
    /** @var list<array{string, int}> */
    public static array $runs = [];

    public function __invoke(UserProbeCommand $command): void
    {
        $failedBefore = \in_array($command->value, array_column(self::$runs, 0), true);
        self::$runs[] = [$command->value, get_current_user_id()];

        if ($command->fail && (!$failedBefore || str_starts_with($command->value, 'always'))) {
            throw new UnrecoverableMessageHandlingException('probe: fails once');
        }
    }
}
