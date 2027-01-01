<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Runtime;

use Closure;
use DateTimeZone;
use InvalidArgumentException;
use Middag\WordPress\Bus\WpFailureTable;
use Middag\WordPress\Database\WpSqlIdentifier;
use Middag\WordPress\Security\WpCapabilityMap;
use Symfony\Component\HttpFoundation\Session\Flash\AutoExpireFlashBag;
use Symfony\Component\HttpFoundation\Session\Flash\FlashBag;

/**
 * The plugin's values, carried to the base kernel, to {@see WpBootstrap} and
 * to the lifecycle.
 *
 * The constructor validates every value. The default capability map is empty
 * and denies every key: it grants nothing.
 *
 * @api
 */
final readonly class WpPluginOptions
{
    private const string COMPONENT_PATTERN = '/^[a-z][a-z0-9_-]{0,39}$/D';

    private const string PREFIX_PATTERN = '/^[a-z0-9_]+$/D';

    /** The cache group `WpObjectCacheAdapter` accepts. */
    private const string CACHE_GROUP_PATTERN = '/^[a-z0-9_]{1,40}$/D';

    public string $cacheGroup;

    public string $textDomain;

    /** The failure table after the site prefix, <table prefix>messenger_failures; null when the plugin has none. */
    public ?string $failureTable;

    /**
     * @param string       $pluginFile         the main file: its header gives the version, its directory the base path
     * @param string       $componentName      ^[a-z][a-z0-9_-]{0,39}$
     * @param string       $tablePrefix        prefix of the plugin's tables after the site prefix: ^[a-z0-9_]+$, never empty
     * @param int          $schemaVersion      0 means the plugin has no tables
     * @param null|string  $cacheGroup         [a-z0-9_]{1,40}; the component name with '-' as '_' when null
     * @param null|string  $textDomain         the component name when null
     * @param bool         $failureTable       true when the plugin has an async transport: its failure table is <table prefix>messenger_failures; under declare(strict_types=1) a string is a TypeError, without it PHP coerces a non-empty string to true
     * @param null|Closure $bearerTokenCheck   Closure(): ?int, the id of the user the token of this request authenticated, or null;
     *                                         confirm only when the token itself set the current user: it is the only
     *                                         cross-origin guard of a write by a bearer token
     * @param null|string  $vendorDirectory    the plugin's own vendor directory; <plugin directory>/vendor when null
     * @param null|string  $containerDirectory where the compiled container is dumped; the uploads default when null
     * @param class-string $flashBag           the session's flash bag: FlashBag (a message lives until it is read) or AutoExpireFlashBag (exactly one request)
     * @param null|string  $privateDirectory   the protected store; <uploads basedir>/middaglib-private/<plugin slug>-<segment> when null
     * @param int          $maxRedeliveries    how many times the host redelivers what no retry strategy counts (a delivery that does not decode, one that never began because the plugin was inactive or did not boot) before it goes to the failure table; 1 to 50
     * @param null|string  $scheduleTimezone   the time zone of a `#[RecurringCommand]` cron that names none, such as `America/Sao_Paulo`; UTC when null
     *
     * @throws InvalidArgumentException when a value does not match its pattern
     */
    public function __construct(
        public string $pluginFile,
        public string $componentName,
        public string $tablePrefix,
        public int $schemaVersion = 0,
        public WpCapabilityMap $capabilities = new WpCapabilityMap([], []),
        ?string $cacheGroup = null,
        ?string $textDomain = null,
        bool $failureTable = false,
        public ?Closure $bearerTokenCheck = null,
        public ?string $vendorDirectory = null,
        public ?string $containerDirectory = null,
        public string $flashBag = FlashBag::class,
        public ?string $privateDirectory = null,
        public int $maxRedeliveries = 5,
        public ?string $scheduleTimezone = null,
    ) {
        if ($scheduleTimezone !== null && !\in_array($scheduleTimezone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) {
            throw new InvalidArgumentException(sprintf('The time zone of the schedule must be a name such as America/Sao_Paulo, "%s" given.', WpSqlIdentifier::excerpt($scheduleTimezone)));
        }

        if ($pluginFile === '' || !str_ends_with($pluginFile, '.php')) {
            throw new InvalidArgumentException('The plugin file must be the path of the plugin main PHP file.');
        }

        if (preg_match(self::COMPONENT_PATTERN, $componentName) !== 1) {
            throw new InvalidArgumentException(sprintf('The component name must match ^[a-z][a-z0-9_-]{0,39}$, "%s" given.', WpSqlIdentifier::excerpt($componentName)));
        }

        if (preg_match(self::PREFIX_PATTERN, $tablePrefix) !== 1) {
            throw new InvalidArgumentException(sprintf('The plugin table prefix must match [a-z0-9_]+ and not be empty, "%s" given.', WpSqlIdentifier::excerpt($tablePrefix)));
        }

        if ($schemaVersion < 0) {
            throw new InvalidArgumentException(sprintf('The schema version must be 0 or more, %d given.', $schemaVersion));
        }

        $this->cacheGroup = $cacheGroup ?? str_replace('-', '_', $componentName);
        $this->textDomain = $textDomain ?? $componentName;

        if (preg_match(self::CACHE_GROUP_PATTERN, $this->cacheGroup) !== 1) {
            throw new InvalidArgumentException(sprintf('The cache group must match [a-z0-9_]{1,40}, "%s" given.', WpSqlIdentifier::excerpt($this->cacheGroup)));
        }

        if (preg_match(self::COMPONENT_PATTERN, $this->textDomain) !== 1) {
            throw new InvalidArgumentException(sprintf('The text domain must match ^[a-z][a-z0-9_-]{0,39}$, "%s" given.', WpSqlIdentifier::excerpt($this->textDomain)));
        }

        if ($failureTable && preg_match(WpFailureTable::PATTERN, $tablePrefix . WpFailureTable::SUFFIX) !== 1) {
            throw new InvalidArgumentException(sprintf('A plugin with a failure table has a table prefix of at most 23 characters that starts with a letter, "%s" given.', WpSqlIdentifier::excerpt($tablePrefix)));
        }

        $this->failureTable = $failureTable ? $tablePrefix . WpFailureTable::SUFFIX : null;

        if ($maxRedeliveries < 1 || $maxRedeliveries > 50) {
            throw new InvalidArgumentException(sprintf('The redelivery cap must be between 1 and 50, %d given.', $maxRedeliveries));
        }

        if ($failureTable && $schemaVersion < 1) {
            throw new InvalidArgumentException('The schema step creates the failure table: a plugin with a failure table has a schema version of 1 or more.');
        }

        if (!\in_array($flashBag, [FlashBag::class, AutoExpireFlashBag::class], true)) {
            throw new InvalidArgumentException(sprintf('The flash bag is %s or %s, "%s" given.', FlashBag::class, AutoExpireFlashBag::class, WpSqlIdentifier::excerpt($flashBag)));
        }

        foreach (['vendorDirectory' => $vendorDirectory, 'containerDirectory' => $containerDirectory, 'privateDirectory' => $privateDirectory] as $name => $directory) {
            if ($directory === '') {
                throw new InvalidArgumentException(sprintf('The %s must be null or a path, an empty string given.', $name));
            }
        }
    }

    /**
     * The plugin's own vendor directory: the configured one, or the plugin
     * directory's `vendor/`.
     */
    public function vendorPath(): string
    {
        return $this->vendorDirectory ?? \dirname($this->pluginFile) . '/vendor';
    }

    /**
     * The slug of the plugin: the name of its directory, lowercased, with every
     * run of characters outside `[a-z0-9_-]` written as `-`, and `plugin` when
     * nothing is left. The library names the folders of the plugin under the
     * uploads with it.
     *
     * A plugin that builds a piece of the library by itself, such as its
     * protected store in the uninstall, passes this slug and reaches the same
     * folder.
     */
    public function pluginSlug(): string
    {
        $slug = ltrim((string) preg_replace('/[^a-z0-9_-]+/', '-', strtolower(basename(\dirname($this->pluginFile)))), '-_');

        return $slug === '' ? 'plugin' : $slug;
    }

    /**
     * Name of the option that holds the plugin's schema version.
     */
    public function versionOption(): string
    {
        return $this->tablePrefix . 'schema_version';
    }
}
