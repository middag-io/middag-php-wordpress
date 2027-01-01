<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Cases\VersionSkew;

use Middag\Framework\Http\Inertia\InertiaConfiguration;
use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Runtime\NoAuthenticator;
use Middag\Framework\Tests\Cases\Applications;
use Middag\Framework\Tests\Cases\TemporaryProject;
use Middag\Framework\Tests\Cases\VersionSkew\App\src\PageController;
use Middag\WordPress\Tests\Cases\Host\FrameworkCases;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Opens a page of the version that built it, and then asks the server of the
 * other version, as the browser does. What the browser remembers or finds missing
 * has no answer here.
 */
final class VersionSkewAdapter
{
    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function screen(array $step): array
    {
        PageController::$saved = false;
        $held = $this->send($step['built'], Request::create('/page', server: ['HTTP_X_INERTIA' => 'true']))->headers->get('X-Inertia-Version');
        $response = $this->send($step['server'], Request::create('/page', $step['doing'] === 'save' ? 'POST' : 'GET', server: ['HTTP_X_INERTIA' => 'true', 'HTTP_X_INERTIA_VERSION' => $held]));

        return ['does' => match (true) {
            $response->getStatusCode() === 409 && str_ends_with((string) $response->headers->get('X-Inertia-Location'), '/page') => 'reload',
            $step['doing'] === 'save' && PageController::$saved, $response->getStatusCode() === 200 => 'go_on',
            default => 'status ' . $response->getStatusCode(),
        }];
    }

    private function send(string $version, Request $request): Response
    {
        $project = TemporaryProject::from(FrameworkCases::folder() . '/VersionSkew/App');

        try {
            return Applications::start(
                projectDir: $project->directory,
                debug: false,
                authenticator: NoAuthenticator::None,
                accessDefault: AccessDefault::Public,
                environment: 'test',
                trustedHosts: ['^localhost$'],
                rateLimit: null,
                inertia: new InertiaConfiguration(version: $version),
            )->handle($request);
        } finally {
            $project->remove();
        }
    }
}
