<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Cases\Start;

use FilesystemIterator;
use LogicException;
use Middag\Framework\Tests\Cases\Access\WebServer;
use Middag\Framework\Tests\Cases\Injection\Parts;
use Middag\Framework\Tests\Cases\TemporaryProject;
use Middag\WordPress\Tests\Cases\Host\FrameworkCases;
use Middag\WordPress\Tests\Cases\Host\HostedApplication;
use Middag\WordPress\Tests\Cases\Host\Site;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use stdClass;
use Symfony\Component\DependencyInjection\Attribute\When;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Writes the parts of a case as the classes of a plugin, and asks a site that has
 * it, in a web server: each request is a new process of WordPress, as in a site.
 * What the start says is what the site has after it: the page of the administration,
 * the log, and the routes of the plugin.
 *
 * WordPress has no option for the environment, for the details of an error or for a
 * route with no mark: they are `WP_ENVIRONMENT_TYPE`, `WP_DEBUG` and nothing.
 */
final class StartAdapter
{
    private const string API = '/wp-json/proof/v1';

    /** @var array<string, array{project: TemporaryProject, parts: Parts, server: WebServer}> */
    private array $sites = [];

    /** @var list<TemporaryProject> */
    private array $projects = [];

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function start(array $step): array
    {
        $name = $step['app'] ?? '';
        $before = $this->sites[$name] ?? null;
        if ($before !== null) {
            $before['server']->stop();
        }
        $this->projects[] = $project = TemporaryProject::from(FrameworkCases::folder() . '/Start/App');
        $parts = new Parts($project->directory);
        $this->write($step, $project, $parts);

        if (isset($step['prepared'])) {
            // What another start left on the disk of this same plugin.
            $first = $this->server(['version' => $step['prepared']] + $step, $project);
            $first->request('GET', '/');
            $first->stop();
        }

        $files = $this->filesOnDisk();
        $server = $this->server($step, $project);
        $this->sites[$name] = ['project' => $project, 'parts' => $parts, 'server' => $server];
        $home = $server->request('GET', '/');
        $said = json_decode((string) file_get_contents("{$project->directory}/start.json"), true, 512, JSON_THROW_ON_ERROR);
        $answer = ['host' => $home['status'] < Response::HTTP_INTERNAL_SERVER_ERROR ? 'up' : 'down', 'tries' => $said['tries']];

        if ($said['error'] !== null) {
            return $answer + ['started' => false, 'errors' => $this->errors($said['error'], $parts), 'notice' => str_contains($this->administration($server), 'failed to start and is inactive')];
        }

        $fails = $server->request('GET', self::API . '/fails', ['Accept' => 'application/json']);

        return $answer + [
            'started' => true,
            'errors' => [],
            'rebuilt' => array_diff($this->filesOnDisk(), $files) !== [],
            'left_out' => $this->leftOut($project, $parts),
            'details' => str_contains($fails['body'], 'the text of the error'),
            'access' => $this->access($step),
        ];
    }

    /**
     * Asks the container that a plugin has after the start, and not its declared type.
     *
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function bind(array $step): array
    {
        try {
            $container = (new HostedApplication($this->sites[$step['app'] ?? '']['project']->directory, []))->container();

            if (!method_exists($container, 'set')) {
                return ['error' => 'already_started'];
            }

            $part = new stdClass();

            try {
                $container->set($step['name'], $part);
            } catch (LogicException) {
                return ['error' => 'already_started'];
            }

            return ['error' => $container->get($step['name']) === $part ? null : 'not_kept'];
        } finally {
            Site::forget();
        }
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function request(array $step): array
    {
        $site = $this->sites[''] ?? $this->together();
        $api = ($step['app'] ?? 'one') === 'one' ? self::API : '/wp-json/other/v1';
        $answer = $site['server']->request('GET', $api . '/show' . (isset($step['person']) ? "?person={$step['person']}" : ''), ['Accept' => 'application/json']);
        $said = json_decode((string) file_get_contents("{$site['project']->directory}/start.json"), true, 512, JSON_THROW_ON_ERROR);

        return ['status' => $answer['status'], 'tries' => $said['tries']] + (array) json_decode($answer['body'], true);
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function prepared(array $step): array
    {
        $files = $this->filesOnDisk();
        $found = array_filter($files, static fn (string $file): bool => str_contains((string) file_get_contents($file), $step['look_for']));

        return ['has_secret' => $files === [] ? null : $found !== []];
    }

    public function remove(): void
    {
        array_map(static fn (array $site) => $site['server']->stop(), $this->sites);
        array_map(static fn (TemporaryProject $project) => $project->remove(), $this->projects);
        array_map(unlink(...), $this->filesOnDisk());
    }

    /**
     * What the page of a route with no mark gets: the plugin does not start with one.
     *
     * @param array<string, mixed> $step
     */
    private function access(array $step): string
    {
        $this->projects[] = $project = TemporaryProject::from(FrameworkCases::folder() . '/Start/App');
        $this->write(['no_mark' => true] + $step, $project, new Parts($project->directory));

        try {
            new HostedApplication($project->directory, []);
        } catch (Throwable $throwable) {
            return str_contains($throwable->getMessage(), 'requires login and declares no capability') ? 'closed' : $throwable->getMessage();
        } finally {
            Site::forget();
        }

        return 'open';
    }

    private function administration(WebServer $server): string
    {
        $cookies = [];

        foreach ($server->request('POST', '/wp-login.php', ['Content-Type' => 'application/x-www-form-urlencoded'], 'log=admin&pwd=password')['headers']['set-cookie'] ?? [] as $line) {
            $cookies[] = explode(';', $line, 2)[0];
        }

        return $server->request('GET', '/wp-admin/', ['Cookie' => implode('; ', $cookies)])['body'];
    }

    /**
     * One site with the two plugins, that start in each request of it.
     *
     * @return array{project: TemporaryProject, parts: Parts, server: WebServer}
     */
    private function together(): array
    {
        $this->sites['one']['server']->stop();
        $this->sites['one']['server'] = $this->server(['environment' => 'production'], $this->sites['one']['project'], $this->sites['two']['project']->directory);

        return $this->sites['one'];
    }

    /** @param array<string, mixed> $step */
    private function server(array $step, TemporaryProject $project, string $other = ''): WebServer
    {
        $debug = ($step['debug'] ?? false) ? '1' : '0';

        return new WebServer(__DIR__ . '/../Host/web.php', $project->directory, [
            'CASE_FOLDER' => $project->directory,
            'CASE_SITE' => __DIR__ . '/site.php',
            'CASE_STEP' => json_encode($step, JSON_THROW_ON_ERROR),
            'CASE_OTHER' => $other,
            'CASE_API_KEY' => $step['settings']['api_key'] ?? 'none',
            'CASES_DEBUG' => $debug,
            'CASES_DISPLAY' => $debug,
        ]);
    }

    /** @param array<string, mixed> $step */
    private function write(array $step, TemporaryProject $project, Parts $parts): void
    {
        $develop = $step['only_to_develop'] ?? [];
        $names = array_column($step['parts'], 0);
        $parts->write(array_map(static fn (array $part): array => ['name' => $part[0], 'needs' => $part[1], 'open' => true]
            + (in_array($part[0], $develop, true) ? ['mark' => '#[\\' . When::class . "('dev')]"] : []), $step['parts']));
        $home = in_array('home', $names, true) ? 'Home' : '\stdClass';
        // What one request keeps, in a service with the tag that asks for the reset.
        $parts->file('keeper', "#[\\Symfony\\Component\\DependencyInjection\\Attribute\\AutoconfigureTag('kernel.reset', ['method' => 'reset'])]\nfinal class Keeper implements \\Symfony\\Contracts\\Service\\ResetInterface\n{\n    public ?string \$person = null;\n\n    public function reset(): void\n    {\n        \$this->person = null;\n    }\n}");
        $title = $step['title'] ?? 'none';
        $parts->file('page', <<<PHP
            use Middag\\Framework\\Http\\Attribute\\Auth;
            use Symfony\\Component\\DependencyInjection\\Attribute\\Autowire;
            use Symfony\\Component\\HttpFoundation\\JsonResponse;
            use Symfony\\Component\\HttpFoundation\\Request;
            use Symfony\\Component\\Routing\\Attribute\\Route;

            final class Page
            {
                public function __construct(private Keeper \$keeper, #[Autowire('{$title}')] private string \$title, #[Autowire('%env(default::CASE_API_KEY)%')] private ?string \$key, private ?{$home} \$home = null) {}

                #[Route('/show', methods: ['GET'])]
                #[Auth(login: false)]
                public function show(Request \$request): JsonResponse
                {
                    if (\$request->query->has('person')) {
                        \$this->keeper->person = \$request->query->getString('person');
                    }

                    return new JsonResponse(['sees' => \$this->keeper->person, 'title' => \$this->title, 'built' => \$this->home === null ? 0 : \$this->home::\$count]);
                }

                #[Route('/fails', methods: ['GET'])]
                #[Auth(login: false)]
                public function fails(): JsonResponse
                {
                    throw new \\RuntimeException('the text of the error');
                }
            }
            PHP);

        if ($step['no_mark'] ?? false) {
            $parts->file('no_mark', "final class NoMark\n{\n    #[\\Symfony\\Component\\Routing\\Attribute\\Route('/no-mark', methods: ['GET'])]\n    public function open(): \\Symfony\\Component\\HttpFoundation\\JsonResponse\n    {\n        return new \\Symfony\\Component\\HttpFoundation\\JsonResponse([]);\n    }\n}");
        }
    }

    /** @return list<string> the containers that a start left ready on the disk */
    private function filesOnDisk(): array
    {
        $folder = (string) getenv('CASES_UPLOADS');

        return array_values(array_map(
            static fn (SplFileInfo $file): string => $file->getPathname(),
            array_filter(iterator_to_array(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS)), false), static fn (SplFileInfo $file): bool => $file->getExtension() === 'php' && str_contains($file->getPathname(), '/container/') && $file->getFilename() !== 'index.php'),
        ));
    }

    /** @return list<string> */
    private function leftOut(TemporaryProject $project, Parts $parts): array
    {
        preg_match('/Left out in production[^:]*: ([^|]+?) \|/', (string) file_get_contents("{$project->directory}/server.log"), $match);

        return isset($match[1]) ? array_map($parts->nameOf(...), explode(', ', $match[1])) : [];
    }

    /**
     * What the start told, in the words of the cases. What is not known stays as it is.
     *
     * @return list<string>
     */
    private function errors(string $message, Parts $parts): array
    {
        $lines = preg_split('/\n- /', $message) ?: [];

        if (count($lines) > 1) {
            array_shift($lines);
        }

        return array_map(static fn (string $line): string => match (1) {
            preg_match('/service "([^"]+)": argument "\$\w+" of method "[^"]+" references (?:interface|class) "([^"]+)" but no such service exists\./', $line, $match) => $parts->nameOf($match[1]) . ' needs ' . $parts->nameOf($match[2]),
            preg_match('/^Circular reference detected .* path: "([^"]+)"/', $line, $match) => 'circle ' . implode(' > ', array_map($parts->nameOf(...), explode(' -> ', $match[1]))),
            preg_match('/^Nobody said the environment|^The "environment" option "[^"]+" is not dev, test, prod/', $line) => 'environment unknown',
            preg_match('/production does not start with the details of an error on/', $line) => 'debug in production',
            preg_match('/^The "accessDefault" option is Public but an "authenticator" is given/', $line) => 'access is closed by the code',
            preg_match('/^The redelivery cap must be between/', $line) => 'settings wrong',
            default => $line,
        }, $lines);
    }
}
