<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Cases\UserInterface;

use LogicException;
use Middag\Framework\Tests\Cases\Access\WebServer;

/**
 * Asks the REST API of a site in the web server of PHP, and reads the headers as a
 * browser does. The server is a real one because WordPress and the library each send
 * the headers of another site, and only what reaches the browser says who won.
 */
final readonly class UserInterfaceAdapter
{
    private WebServer $server;

    public function __construct(string $folder)
    {
        $this->server = new WebServer(__DIR__ . '/../Host/web.php', $folder, ['CASE_FOLDER' => $folder, 'CASE_SITE' => __DIR__ . '/site.php']);
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function open(array $step): array
    {
        $status = $step['status'] ?? 200;
        $answer = $this->ask('/text?' . http_build_query(['content' => $step['content'], 'status' => $status]));

        if ($answer['status'] !== $status || $answer['body'] !== $step['content']) {
            throw new LogicException("Another answer came: {$answer['status']} {$answer['body']}");
        }

        // Without this header the browser looks at the content, and guesses.
        return ['opened_as' => ($answer['headers']['x-content-type-options'] ?? []) === ['nosniff'] ? strtok($answer['headers']['content-type'][0], ';') : 'guessed'];
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function read_from(array $step): array
    {
        $answer = $this->ask('/shared', ['Origin' => $step['site']]);

        if ($answer['status'] !== 200) {
            throw new LogicException("Another answer came: {$answer['status']} {$answer['body']}");
        }

        return ['reads' => array_intersect($answer['headers']['access-control-allow-origin'] ?? [], ['*', $step['site']]) !== []];
    }

    public function stop(): void
    {
        $this->server->stop();
    }

    /**
     * @param array<string, string> $headers
     *
     * @return array{status: int, headers: array<string, list<string>>, body: string}
     */
    private function ask(string $path, array $headers = []): array
    {
        return $this->server->request('GET', "/wp-json/proof/v1{$path}", $headers + ['Host' => 'localhost']);
    }
}
