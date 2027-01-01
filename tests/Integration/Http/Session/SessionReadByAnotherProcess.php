<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Http\Session;

use PHPUnit\Framework\Assert;

/**
 * Reads a session in a new PHP process, with its own WordPress, as the next
 * request of a visitor does: nothing of the memory of the test is there.
 */
final class SessionReadByAnotherProcess
{
    private function __construct() {}

    /**
     * @param array<string, string> $cookies
     * @param string                $server  the directory of an {@see Fixture\ObjectCacheInFiles}; none when empty
     *
     * @return array<string, mixed>
     */
    public static function read(string $component, array $cookies, string $server = ''): array
    {
        $process = proc_open([PHP_BINARY, __DIR__ . '/Fixture/read-session.php', $component, json_encode($cookies, \JSON_THROW_ON_ERROR), $server], [['file', '/dev/null', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
        Assert::assertIsResource($process);
        $said = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);
        Assert::assertSame(0, proc_close($process), $said . $errors);
        $read = json_decode($said, true);
        Assert::assertIsArray($read, $said . $errors);

        return $read;
    }
}
