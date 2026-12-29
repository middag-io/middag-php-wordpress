<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Cases\Grants;

use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Runtime\NoAuthenticator;
use Middag\Framework\Tests\Cases\Applications;
use Middag\Framework\Tests\Cases\Grants\App\src\Things;
use Middag\Framework\Tests\Cases\RunningApplication;
use Symfony\Component\HttpFoundation\Request;
use WP_User;

/**
 * Opens and writes the things of the case. Who may reach each one is of the
 * application, and the case g17 is not about it: the person may do both.
 */
final class GrantsAdapter
{
    private const array NAMES = ['doc.read' => 'proof_doc_read', 'doc.write' => 'proof_doc_write', 'doc.export' => 'proof_doc_export'];

    private readonly RunningApplication $application;

    /** @var array<string, int> */
    private array $people = [];

    /** @param array<string, mixed> $suite */
    public function __construct(array $suite, string $folder)
    {
        Things::$states = array_column(array_map(static fn (string $id, array $thing): array => [$id, $thing['state']], array_keys($suite['world']['things']), $suite['world']['things']), 1, 0);
        $this->application = Applications::start(
            projectDir: $folder,
            debug: false,
            authenticator: NoAuthenticator::None,
            accessDefault: AccessDefault::Public,
            environment: 'test',
            trustedHosts: ['^localhost$'],
        );
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function open(array $step): array
    {
        $request = Request::create("/things/{$step['thing']}", isset($step['action']) ? 'POST' : 'GET', server: ['HTTP_ACCEPT' => 'application/json', 'HTTP_ORIGIN' => 'http://localhost', 'HTTP_X_WP_NONCE' => wp_create_nonce('wp_rest')]);
        $response = $this->application->handle($request);
        $this->application->terminate($request, $response);
        $body = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        return ['status' => $response->getStatusCode(), 'code' => $body['error'] ?? null, 'why' => $body['message'] ?? null];
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function give(array $step): array
    {
        return ['done' => in_array($step['role'], $this->person($step['to'], $step['role'])->roles, true)];
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function may(array $step): array
    {
        return ['may' => user_can($this->people[$step['person']], self::NAMES[$step['permission']])];
    }

    public function leave(): void
    {
        array_map(remove_role(...), ['reception', 'reader']);
        get_role('author')->remove_cap(self::NAMES['doc.export']);
    }

    private function person(string $name, string $role): WP_User
    {
        $this->people[$name] = username_exists($name) ?: wp_insert_user(['user_login' => $name, 'user_pass' => 'secret', 'user_email' => "{$name}@example.org"]);
        $person = new WP_User($this->people[$name]);
        $person->set_role($role);

        return $person;
    }
}
