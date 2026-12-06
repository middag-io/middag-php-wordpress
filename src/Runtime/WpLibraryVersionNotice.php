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

use Closure;
use Middag\Framework\Kernel\Version\LibraryVersionGuard;
use Middag\Framework\Kernel\Version\LibraryVersionMismatch;
use Middag\Framework\Kernel\Version\LibraryVersionNoticeInterface;
use Middag\Framework\Logging\ErrorLogFallbackLogger;
use Middag\WordPress\Support\HookSupport;

/**
 * The WordPress channel of the framework's `LibraryVersionGuard` (WP-011,
 * "Library versions across products").
 *
 * {@see notify()} keeps each result in one site transient under its
 * fingerprint, so the guard logs a standing mismatch once per site;
 * {@see reconcile()} drops what a later check of the product no longer
 * returns; {@see render()} prints the product's stored results on
 * `admin_notices` (`network_admin_notices` on a network) for a user who can
 * activate plugins (`manage_network_plugins` on a network). The text is
 * escaped, names products and plugin folders only and shows no file path.
 *
 * @internal
 */
final class WpLibraryVersionNotice implements LibraryVersionNoticeInterface
{
    /** The site transient that holds the stored results, keyed by fingerprint. */
    public const string TRANSIENT = 'middag_library_versions';

    private const string OUTSIDE = "a copy outside the site's plugins";

    private bool $storeFailureReported = false;

    /**
     * @param string                                                  $product         the product's component name
     * @param string                                                  $vendorDirectory the product's own vendor directory
     * @param null|Closure(): (null|array<string, null|array<mixed>>) $source          the guard's source of Composer sets; the guard
     *                                                                                 reads Composer's registered loaders when null
     */
    public function __construct(
        private readonly string $product,
        private readonly string $vendorDirectory,
        private readonly ?Closure $source = null,
    ) {}

    /**
     * Register {@see render()} on the admin notice hook of the context.
     */
    public function register(): void
    {
        HookSupport::addAction($this->network() ? 'network_admin_notices' : 'admin_notices', $this->render(...));
    }

    public function notify(LibraryVersionMismatch $mismatch): bool
    {
        $fingerprint = $mismatch->fingerprint();
        $stored = $this->stored();

        if (isset($stored[$fingerprint])) {
            return false;
        }

        $stored[$fingerprint] = [
            'product' => $mismatch->product,
            'unverifiable' => $mismatch->isUnverifiable(),
            'package' => $mismatch->package,
            'expected' => $mismatch->expected,
            'found' => $mismatch->found,
            'other' => $mismatch->isUnverifiable() ? null : self::copyName($mismatch->otherVendorDir),
        ];

        if (set_site_transient(self::TRANSIENT, $stored)) {
            return true;
        }

        // The store failed: the guard logs once per process, not on every check.
        $first = !$this->storeFailureReported;
        $this->storeFailureReported = true;

        return $first;
    }

    /**
     * Remove this product's stored results that a check no longer returned.
     *
     * @param list<LibraryVersionMismatch> $results what the check of this product returned
     */
    public function reconcile(array $results): void
    {
        $stored = $this->stored();
        $current = [];

        foreach ($results as $result) {
            $current[$result->fingerprint()] = true;
        }

        $kept = array_filter(
            $stored,
            fn (array $row, string $fingerprint): bool => $row['product'] !== $this->product || isset($current[$fingerprint]),
            ARRAY_FILTER_USE_BOTH,
        );

        if (\count($kept) === \count($stored)) {
            return;
        }

        if ($kept === []) {
            delete_site_transient(self::TRANSIENT);

            return;
        }

        set_site_transient(self::TRANSIENT, $kept);
    }

    /**
     * Run a check now, when every active plugin's main file is included, and
     * print this product's stored results for an administrator.
     */
    public function render(): void
    {
        if (!current_user_can($this->network() ? 'manage_network_plugins' : 'activate_plugins')) {
            return;
        }

        $guard = new LibraryVersionGuard(new ErrorLogFallbackLogger(), $this, $this->source);
        $this->reconcile($guard->check($this->product, $this->vendorDirectory));

        foreach ($this->stored() as $row) {
            if ($row['product'] !== $this->product) {
                continue;
            }

            printf('<div class="notice notice-warning"><p>%s</p></div>', esc_html(self::message($row)));
        }
    }

    /**
     * @param array{product: string, unverifiable: bool, package: ?string, expected: ?string, found: ?string, other: ?string} $row
     */
    private static function message(array $row): string
    {
        if ($row['unverifiable']) {
            return sprintf('The library versions could not be compared for the product "%s".', $row['product']);
        }

        return sprintf(
            'The product "%s" ships %s %s, but %s ships %s. The fixes of the higher version may not be active.',
            $row['product'],
            (string) $row['package'],
            (string) $row['expected'],
            (string) $row['other'],
            (string) $row['found'],
        );
    }

    /**
     * The plugin folder that holds a vendor directory, or the fixed phrase for
     * a copy that is not in the plugin directories. Never a path.
     */
    private static function copyName(?string $vendorDirectory): string
    {
        $real = null === $vendorDirectory ? false : realpath($vendorDirectory);

        if (false === $real) {
            return self::OUTSIDE;
        }

        foreach (['WP_PLUGIN_DIR', 'WPMU_PLUGIN_DIR'] as $constant) {
            if (!\defined($constant)) {
                continue;
            }

            $base = realpath((string) \constant($constant));

            if (false === $base || !str_starts_with($real, $base . \DIRECTORY_SEPARATOR)) {
                continue;
            }

            $folder = explode(\DIRECTORY_SEPARATOR, substr($real, \strlen($base) + 1), 2)[0];

            if ('' !== $folder) {
                return sprintf('the plugin "%s"', $folder);
            }
        }

        return self::OUTSIDE;
    }

    /**
     * @return array<string, array{product: string, unverifiable: bool, package: ?string, expected: ?string, found: ?string, other: ?string}>
     */
    private function stored(): array
    {
        $value = get_site_transient(self::TRANSIENT);
        $rows = [];

        if (!\is_array($value)) {
            return $rows;
        }

        foreach ($value as $fingerprint => $row) {
            if (!\is_string($fingerprint) || !\is_array($row) || !\is_string($row['product'] ?? null)) {
                continue;
            }

            $rows[$fingerprint] = [
                'product' => $row['product'],
                'unverifiable' => true === ($row['unverifiable'] ?? false),
                'package' => \is_string($row['package'] ?? null) ? $row['package'] : null,
                'expected' => \is_string($row['expected'] ?? null) ? $row['expected'] : null,
                'found' => \is_string($row['found'] ?? null) ? $row['found'] : null,
                'other' => \is_string($row['other'] ?? null) ? $row['other'] : null,
            ];
        }

        return $rows;
    }

    private function network(): bool
    {
        return \function_exists('is_multisite') && is_multisite();
    }
}
