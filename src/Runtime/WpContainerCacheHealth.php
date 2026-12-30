<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Runtime;

namespace Middag\WordPress\Runtime;

use Middag\WordPress\Support\HookSupport;

/**
 * A test of the Site Health screen of WordPress: on nginx, which reads no
 * `.htaccess`, the directory of the container dump is inside what the web server
 * serves. It gives the rule to copy and the other way out, a directory outside.
 *
 * It asks the web server nothing, so it cannot see that the rule is there. A site
 * where nginx is only in front of another server is not told: WordPress sees the
 * other one.
 *
 * @internal
 */
final readonly class WpContainerCacheHealth
{
    public function __construct(
        private string $componentName,
        private string $directory,
    ) {}

    public function register(): void
    {
        HookSupport::addFilter('site_status_tests', $this->add(...));
    }

    /**
     * @param array<string, array<string, mixed>> $tests
     *
     * @return array<string, array<string, mixed>>
     */
    public function add(array $tests): array
    {
        $path = ($GLOBALS['is_nginx'] ?? false) === true ? $this->servedPath() : null;

        if ($path !== null) {
            $tests['direct'][$this->id()] = [
                'label' => sprintf('Container directory of the plugin "%s"', $this->componentName),
                'test' => fn (): array => $this->result($path),
            ];
        }

        return $tests;
    }

    /**
     * @return array<string, mixed> what Site Health shows; its texts are HTML
     */
    private function result(string $path): array
    {
        return [
            'label' => esc_html(sprintf('Check that nginx refuses the container directory of the plugin "%s"', $this->componentName)),
            'status' => 'recommended',
            'badge' => ['label' => 'Security', 'color' => 'blue'],
            'description' => sprintf(
                '<p>%s</p><pre>%s</pre><p>%s</p>',
                esc_html('The plugin keeps its compiled container in a directory that the web server serves, and nginx does not read the files there that refuse a request. Add this rule to the server block of the site:'),
                esc_html(sprintf("location ^~ \"%s/\" {\n    deny all;\n    return 403;\n}", addcslashes($path, '"\\'))),
                esc_html('Or set the container directory constant of the plugin (WpPluginOptions::$containerDirectory) to a directory outside the document root. WordPress cannot see the rule, so this check stays after you add it.'),
            ),
            'actions' => '',
            'test' => $this->id(),
        ];
    }

    private function id(): string
    {
        return 'middaglib_container_' . $this->componentName;
    }

    /**
     * The path of the directory in an address of the site, or null when it is
     * outside the directories of WordPress that the web serves.
     */
    private function servedPath(): ?string
    {
        $uploads = wp_upload_dir(null, false);
        $places = [[$uploads['basedir'], $uploads['baseurl']], [\constant('WP_CONTENT_DIR'), content_url()], [\constant('ABSPATH'), site_url()]];
        $directory = $this->real($this->directory);

        foreach ($places as [$place, $address]) {
            $place = $this->real($place);

            if (WpPrivateDirectory::isUnder($directory, [$place])) {
                return rtrim((string) wp_parse_url($address, PHP_URL_PATH), '/') . substr($directory, \strlen($place));
            }
        }

        return null;
    }

    private function real(string $path): string
    {
        $real = realpath($path);

        return rtrim($real === false ? $path : $real, '/');
    }
}
