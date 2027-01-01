<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Cases\Integration;

use Middag\Framework\Tests\Cases\Applications;
use Middag\Framework\Tests\Cases\RunningApplication;
use Middag\WordPress\Tests\Cases\Host\Words;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;

/**
 * Asks the interface that a plugin publishes in the REST API of the site.
 *
 * The code and the sentence of an error are the ones of the library, and are put in
 * the words of the case here. The form is not: it is what each error has, as the
 * list of its fields.
 */
final class IntegrationAdapter
{
    private readonly RunningApplication $application;

    /** @var array<string, true> the numbers of the requests, one for each */
    private array $requests = [];

    public function __construct(string $folder)
    {
        $this->application = Applications::start(projectDir: $folder, debug: false, environment: 'test', logger: new NullLogger());
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function send(array $step): array
    {
        return $this->ask(Request::create('/orders', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode($step['body'], JSON_THROW_ON_ERROR)));
    }

    /** @return array<string, mixed> */
    private function body(Request $request): array
    {
        $request->headers->set('Accept', 'application/json');

        return json_decode((string) $this->application->handle($request)->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return array{error: null|array<string, mixed>} */
    private function ask(Request $request): array
    {
        $body = $this->body($request);

        if (!isset($body['error'])) {
            return ['error' => null];
        }

        $errors = [];

        foreach ($body['errors'] ?? [] as $path => $messages) {
            foreach (isset($messages['key']) ? [$messages] : (array) $messages as $message) {
                $code = $message['key'] ?? $message;
                $errors[] = ['path' => $path, 'code' => Words::of(Words::ANSWERED, $code)];
            }
        }

        // Each request has a number of its own.
        $request = $body['request'] ?? null;
        $number = $request === null ? null : (isset($this->requests[$request]) ? 'the one of another request' : 'r-1');
        $this->requests[(string) $request] = true;

        return ['error' => [
            'code' => Words::of(Words::ANSWERED, $body['error']),
            'message' => Words::of(Words::SENTENCES, $body['message']),
            'errors' => $errors,
            'request' => $number,
        ]];
    }
}
