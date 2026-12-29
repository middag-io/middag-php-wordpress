<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Cases\Access;

use Middag\Framework\Tests\Cases\Access\App\src\Permissions;
use Middag\Framework\Tests\Cases\Known;
use Middag\Framework\Tests\Cases\Outcome;
use Middag\Framework\Tests\Cases\TemporaryProject;
use Middag\WordPress\Tests\Cases\Host\FrameworkCases;
use Middag\WordPress\Tests\Cases\Host\HostedApplication;
use Middag\WordPress\Tests\Cases\Host\Plugin;
use Middag\WordPress\Tests\Cases\Host\WordPressTestCase;
use PHPUnit\Framework\Attributes\Test;

/** @internal */
class AccessCasesTest extends WordPressTestCase
{
    private TemporaryProject $project;

    private ?AccessAdapter $adapter = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->project = TemporaryProject::from(FrameworkCases::folder() . '/Access/App');
    }

    protected function tearDown(): void
    {
        $this->adapter?->stop();
        $this->project->remove();
        parent::tearDown();
    }

    /** In the place of a02. */
    #[Test]
    public function thePluginDoesNotStartWithARouteThatHasNoDeclaration(): void
    {
        $file = $this->project->directory . '/src/Forgotten.php';
        file_put_contents($file, <<<'PHP'
            <?php

            namespace Middag\Framework\Tests\Cases\Access\App\src;

            use Symfony\Component\HttpFoundation\JsonResponse;
            use Symfony\Component\Routing\Attribute\Route;

            final class Forgotten
            {
                #[Route('/api/forgotten', methods: ['GET'])]
                public function __invoke(): JsonResponse
                {
                    return new JsonResponse([]);
                }
            }
            PHP);

        // The class is of one case, so no autoload knows it.
        if (!class_exists('Middag\Framework\Tests\Cases\Access\App\src\Forgotten', false)) {
            require $file;
        }

        $this->expectExceptionMessageMatches('/Forgotten::__invoke\(\), requires login and declares no capability/');
        new HostedApplication($this->project->directory, [], new Plugin('', capabilities: Permissions::MAP));
    }

    protected static function set(): string
    {
        return 'access';
    }

    protected static function paths(): array
    {
        return ['page', 'page ' . AccessAdapter::OLD_BROWSER];
    }

    protected static function known(): array
    {
        return self::ofTheFramework('a10', 'a18') + [
            'a02' => new Known(Outcome::NotHere, 'It is closed even before: the plugin does not start with a route that has no declaration, as the test above says. So the address does not exist, and nothing runs.', [1 => ['status']]),
            's01' => new Known(Outcome::NotHere, 'The session is of WordPress: its cookie holds for two days, or fourteen when the person asks to be remembered. A plugin changes it by the filter `auth_cookie_expiration`.', [4 => ['status', 'ran']]),
            's02' => new Known(Outcome::NotHere, 'The session is of WordPress. Each sign-in has a new one, and the one of before stays open until it ends.', [3 => ['status', 'ran']]),
        ];
    }

    protected function adapter(array $suite, array $case, string $path): object
    {
        return $this->adapter = new AccessAdapter($suite, $this->project, str_contains($path, AccessAdapter::OLD_BROWSER) ? AccessAdapter::OLD_BROWSER : AccessAdapter::NEW_BROWSER, str_starts_with($path, 'REST'));
    }
}
