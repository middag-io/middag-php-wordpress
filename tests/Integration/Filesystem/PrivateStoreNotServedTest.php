<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Filesystem;

use Middag\WordPress\Filesystem\WpPrivateFilesystem;
use Middag\WordPress\Runtime\WpComponentContext;
use Middag\WordPress\Runtime\WpContainerCache;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * WP-006 row 8: a file of the protected store answers 403 or 404 over Apache,
 * through the deny file the store writes, and over nginx, through the
 * `location` block the documentation publishes. The `php -S` server of the
 * integration suite reads no deny file, so this test serves the WordPress tree
 * of the suite from an `httpd` and an `nginx` container of its own.
 *
 * The store is opened to every reader for the request only, so that the rule,
 * not a file mode, is what refuses it; each server also serves the same file
 * without the rule (200) and a file outside the store (200), so a refusal for
 * any other reason fails the test. The directory of the container dump (WP-011,
 * control b) goes through the same proof. Run by the `private-store-over-http` job
 * of the CI (`--group private-store-over-http`), which has Docker; the
 * integration matrix excludes the group.
 *
 * @internal
 */
#[Group(self::GROUP)]
final class PrivateStoreNotServedTest extends TestCase
{
    public const string GROUP = 'private-store-over-http';

    private const string HTTPD_IMAGE = 'httpd:2.4@sha256:eef26a140e2817b6d9fa9b9eba883eb79b5a40032ca988503c8f7e40f90d0959';

    private const string NGINX_IMAGE = 'nginx:1.27@sha256:6784fb0834aa7dbbe12e3d7471e69c290df3e6ba810dc38b34ae33d3c1c05f7d';

    /** @var list<string> the containers this test started */
    private array $containers = [];

    /** @var list<string> the files this test created outside the store */
    private array $paths = [];

    /** The directory under the uploads that holds what the test wrote. */
    private string $area = '';

    /** The directory of the area this test created, removed with its files. */
    private ?string $store = null;

    /** Whether the area existed before the test; when not, the test removes it. */
    private bool $areaExisted = true;

    protected function tearDown(): void
    {
        foreach ($this->containers as $name) {
            $this->docker(['rm', '-f', '-v', $name], false);
        }

        foreach ($this->paths as $path) {
            @unlink($path);
        }

        $area = $this->area;

        if ($this->store !== null) {
            self::removeTree($this->store, $area);
        }

        if (!$this->areaExisted) {
            self::removeTree($area, $area);
        } elseif (is_dir($area)) {
            chmod($area, 0o750);
        }
    }

    #[Test]
    public function aStoredFileAnswers403Or404OverHttp(): void
    {
        // The uploads directory of the suite's WordPress, as a site has it.
        self::assertTrue(wp_mkdir_p(wp_upload_dir()['basedir']));
        $this->useArea(WpPrivateFilesystem::AREA);
        $store = new WpPrivateFilesystem('store-http-' . bin2hex(random_bytes(3)));
        $store->write('secret.txt', 'the stored secret');

        $file = $this->storedPath($store, 'secret.txt');
        $this->store = \dirname($file);
        $this->assertNotServed($file);
    }

    #[Test]
    public function theContainerDumpAnswers403Or404OverHttp(): void
    {
        self::assertTrue(wp_mkdir_p(wp_upload_dir()['basedir']));
        $this->useArea('middaglib-cache');
        $slug = 'dump-http-' . bin2hex(random_bytes(3));
        $directory = WpContainerCache::defaultDirectory($slug);
        self::assertNotNull($directory);
        $this->store = $this->area . '/' . $slug;
        self::assertTrue((new WpContainerCache(new WpComponentContext('acme', '1.0.0'), $directory, str_repeat('0', 16), false))->ensureDirectory());

        // The two servers run no PHP, so a dump that is served is read as text.
        $file = $directory . '/MiddagWpContainer_acme_00000000_0000000000000000.php';
        file_put_contents($file, "<?php defined('ABSPATH') || exit;");
        $this->assertNotServed($file);
    }

    /**
     * Refused by Apache, through the deny files, and by nginx, through the
     * documented rule, and served by each one without them.
     */
    private function assertNotServed(string $file): void
    {
        $this->openForReading($file);
        $root = rtrim(ABSPATH, '/');
        $url = substr($file, \strlen($root));
        $control = wp_upload_dir()['basedir'] . '/store-http-control-' . bin2hex(random_bytes(3)) . '.txt';
        file_put_contents($control, 'public');
        chmod($control, 0o644);
        $this->paths[] = $control;
        $controlUrl = substr($control, \strlen($root));

        // Apache: the deny file of the area refuses; without it the same file is served.
        $httpd = $this->httpd($root);
        self::assertContains($this->httpStatus($httpd . $url), [403, 404], 'Apache serves no file of the area');
        self::assertSame(200, $this->httpStatus($httpd . $controlUrl), 'Apache serves a file outside the area');
        self::assertFileExists(\dirname($file) . '/.htaccess');
        $kept = [];

        foreach ($this->directoriesOf($file) as $directory) {
            if (is_file($directory . '/.htaccess')) {
                $kept[$directory . '/.htaccess'] = (string) file_get_contents($directory . '/.htaccess');
                unlink($directory . '/.htaccess');
            }
        }

        try {
            self::assertSame(200, $this->httpStatus($httpd . $url), 'without the deny files Apache would serve it: the rule is what refuses');
        } finally {
            foreach ($kept as $path => $contents) {
                file_put_contents($path, $contents);
            }
        }

        // nginx: the documented location block refuses; without it the same file is served.
        self::assertContains($this->httpStatus($this->nginx($root, $this->documentedLocationBlock()) . $url), [403, 404], 'nginx serves no file of the area with the documented rule');
        $bare = $this->nginx($root, '');
        self::assertSame(200, $this->httpStatus($bare . $url), 'without the rule nginx would serve it');
        self::assertSame(200, $this->httpStatus($bare . $controlUrl));
    }

    /**
     * The `location` block the consumer documentation publishes for nginx.
     */
    private function documentedLocationBlock(): string
    {
        $doc = (string) file_get_contents(\dirname(__DIR__, 3) . '/API-STABILITY.md');
        self::assertSame(1, preg_match('/```nginx\s+(location ~\* \/wp-content\/uploads\/' . preg_quote(basename($this->area), '/') . '\/ \{.*?\})\s+```/s', $doc, $match));

        return $match[1];
    }

    private function area(): string
    {
        return $this->area;
    }

    private function useArea(string $name): void
    {
        $this->area = wp_upload_dir()['basedir'] . '/' . $name;
        $this->areaExisted = is_dir($this->area);
    }

    /**
     * The directories between the area, included, and the file.
     *
     * @return list<string>
     */
    private function directoriesOf(string $file): array
    {
        $directories = [];

        for ($directory = \dirname($file); str_starts_with($directory . '/', $this->area . '/'); $directory = \dirname($directory)) {
            $directories[] = $directory;
        }

        return $directories;
    }

    /**
     * Remove a directory tree this test created, never outside the area.
     */
    private static function removeTree(string $directory, string $area): void
    {
        $real = realpath($directory);
        $within = realpath($area);

        if ($real === false || $within === false || !str_starts_with($real . '/', $within . '/')) {
            return;
        }

        foreach ((array) scandir($real) as $entry) {
            if (!\is_string($entry) || $entry === '.' || $entry === '..') {
                continue;
            }

            $path = $real . '/' . $entry;
            is_dir($path) && !is_link($path) ? self::removeTree($path, $area) : @unlink($path);
        }

        @rmdir($real);
    }

    private function storedPath(WpPrivateFilesystem $store, string $name): string
    {
        $area = $this->area;

        foreach ((array) glob($area . '/*/' . $name) as $path) {
            if (\is_string($path) && file_get_contents($path) === 'the stored secret') {
                return $path;
            }
        }

        throw new RuntimeException('The stored file was not found under ' . $area);
    }

    /**
     * The library keeps its directories and files to its owner; the servers of
     * the containers run as another user, which would refuse every file.
     */
    private function openForReading(string $file): void
    {
        foreach ($this->directoriesOf($file) as $directory) {
            chmod($directory, 0o755);
        }

        chmod($file, 0o644);
    }

    private function httpd(string $root): string
    {
        $name = $this->containerName('httpd');
        $this->docker(['run', '-d', '--name', $name, '-p', '127.0.0.1::80', '-v', $root . ':/usr/local/apache2/htdocs:ro', self::HTTPD_IMAGE, 'sh', '-c', "sed -i -e '/<Directory \"\\/usr\\/local\\/apache2\\/htdocs\">/,/<\\/Directory>/ s/AllowOverride None/AllowOverride All/' -e 's/^#LoadModule headers_module/LoadModule headers_module/' conf/httpd.conf && exec httpd-foreground"]);

        return $this->ready($name);
    }

    private function nginx(string $root, string $location): string
    {
        $name = $this->containerName('nginx');
        $conf = sys_get_temp_dir() . '/' . $name . '.conf';
        file_put_contents($conf, "server {\n    listen 80;\n    root /srv/site;\n    " . $location . "\n}\n");
        chmod($conf, 0o644);
        $this->paths[] = $conf;
        $this->docker(['run', '-d', '--name', $name, '-p', '127.0.0.1::80', '-v', $root . ':/srv/site:ro', '-v', $conf . ':/etc/nginx/conf.d/default.conf:ro', self::NGINX_IMAGE]);

        return $this->ready($name);
    }

    private function containerName(string $server): string
    {
        return 'middaglib-store-' . $server . '-' . bin2hex(random_bytes(4));
    }

    /**
     * The base URL of a started container, once it answers.
     */
    private function ready(string $name): string
    {
        $this->containers[] = $name;
        $port = trim($this->docker(['port', $name, '80/tcp']));
        $base = 'http://' . preg_replace('/^0\.0\.0\.0/', '127.0.0.1', strtok($port, "\n"));

        for ($i = 0; $i < 100; ++$i) {
            if ($this->httpStatus($base . '/') !== 0) {
                return $base;
            }

            usleep(100_000);
        }

        throw new RuntimeException('The container ' . $name . ' did not answer: ' . $this->docker(['logs', $name], false));
    }

    private function httpStatus(string $url): int
    {
        $context = stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 5, 'follow_location' => 0]]);
        $body = @file_get_contents($url, false, $context);
        $lines = \function_exists('http_get_last_response_headers') ? (http_get_last_response_headers() ?? []) : ($http_response_header ?? []);

        return $body === false && $lines === [] ? 0 : (int) (explode(' ', $lines[0] ?? '')[1] ?? 0);
    }

    /**
     * @param list<string> $arguments
     */
    private function docker(array $arguments, bool $mustSucceed = true): string
    {
        $process = proc_open(['docker', ...$arguments], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process, 'Docker is required by the ' . self::GROUP . ' group');
        $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($process);

        if ($mustSucceed && $code !== 0) {
            throw new RuntimeException('docker ' . implode(' ', $arguments) . ' failed: ' . $out);
        }

        return $out;
    }
}
