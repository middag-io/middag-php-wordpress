<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Schedule\App\src;

use Middag\Framework\Bus\Contract\UserContextResolverInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The work of every schedule: it says that it began, and goes on until the case
 * ends it. Each run is in a process of the site, so it says it in a file.
 */
final class Runs
{
    public function __construct(private readonly UserContextResolverInterface $user) {}

    #[AsMessageHandler]
    public function nightly(Nightly $command): void
    {
        $this->run('nightly');
    }

    #[AsMessageHandler]
    public function quarter(Quarter $command): void
    {
        $this->run('quarter');
    }

    #[AsMessageHandler]
    public function local(Local $command): void
    {
        $this->run('local');
    }

    #[AsMessageHandler]
    public function localEarly(LocalEarly $command): void
    {
        $this->run('local_early');
    }

    private function run(string $schedule): void
    {
        $file = getenv('CASE_RUN');
        file_put_contents("{$file}.new", json_encode(['schedule' => $schedule, 'person' => $this->user->getCurrentUserId()]));
        rename("{$file}.new", $file);

        while (!is_file("{$file}.end")) {
            usleep(5_000);
        }
    }
}
