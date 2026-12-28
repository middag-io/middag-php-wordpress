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

use Middag\WordPress\Support\PrivacySupport;
use WP_Error;

/**
 * The privacy tool of WordPress while a plugin did not boot: its exporter and
 * its eraser answer an error. The plugin may keep data of the person, and with
 * neither of them the request would look complete.
 *
 * @internal
 */
final readonly class WpBootFailurePrivacy
{
    public function __construct(private string $component) {}

    public function register(): void
    {
        PrivacySupport::registerExporters(fn (array $exporters): array => $exporters + [$this->component . ':' => ['exporter_friendly_name' => $this->component, 'callback' => $this->refuse(...)]]);
        PrivacySupport::registerErasers(fn (array $erasers): array => $erasers + [$this->component . ':' => ['eraser_friendly_name' => $this->component, 'callback' => $this->refuse(...)]]);
    }

    public function refuse(): WP_Error
    {
        return new WP_Error('plugin_inactive', sprintf('The plugin "%s" did not start, so its personal data was not reached. Correct it, and ask again.', $this->component), ['status' => 500]);
    }
}
