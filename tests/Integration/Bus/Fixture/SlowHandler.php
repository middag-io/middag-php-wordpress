<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Bus\Fixture;

use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Says in a directory that it started, and goes on until the file `go` is there.
 *
 * @internal
 */
#[AsMessageHandler]
final class SlowHandler
{
    public function __invoke(SlowCommand $command): void
    {
        $directory = (string) getenv('TURN_DIR');
        touch($directory . '/started-' . getmypid());

        for ($i = 0; $i < 600 && !is_file($directory . '/go'); ++$i) {
            usleep(50_000);
            clearstatcache();
        }
    }
}
