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

/**
 * What the container dump asks the system about a directory (WP-011,
 * "Compiled container and its dump", control d): the user the PHP process
 * runs as, the owner of a path and the system temporary directories.
 *
 * The defaults read the system. A test passes closures to answer for a
 * process user or an owner it cannot produce with real files.
 *
 * @internal
 */
final readonly class WpDumpDirectoryProbe
{
    /** Shared temporary directories that are never a dump directory, besides `sys_get_temp_dir()`. */
    private const array SHARED_TEMPORARY = ['/tmp', '/var/tmp', '/dev/shm'];

    /**
     * @param null|Closure(): ?int               $processUser          the effective user id of the process, null when unknown
     * @param null|Closure(string): ?int         $ownerOf              the owner user id of a path, null when unknown
     * @param null|Closure(): list<string>       $temporaryDirectories the system temporary directories
     * @param null|Closure(string, string): bool $hardLink             gives a file a second name, false when the disk refuses
     */
    public function __construct(
        private ?Closure $processUser = null,
        private ?Closure $ownerOf = null,
        private ?Closure $temporaryDirectories = null,
        private ?Closure $hardLink = null,
    ) {}

    /**
     * The effective user id of the PHP process, or null where the posix
     * functions are not available: the owner check is then skipped.
     */
    public function processUser(): ?int
    {
        if ($this->processUser instanceof Closure) {
            return ($this->processUser)();
        }

        return \function_exists('posix_geteuid') ? posix_geteuid() : null;
    }

    /**
     * Gives a file a second name, and answers false when the disk refuses it
     * or PHP has `link()` disabled, as some shared hosts do.
     */
    public function hardLink(string $from, string $to): bool
    {
        if ($this->hardLink instanceof Closure) {
            return ($this->hardLink)($from, $to);
        }

        return \function_exists('link') && @link($from, $to);
    }

    /**
     * The owner user id of the path, or null when it cannot be read.
     */
    public function ownerOf(string $path): ?int
    {
        if ($this->ownerOf instanceof Closure) {
            return ($this->ownerOf)($path);
        }

        $owner = @fileowner($path);

        return $owner === false ? null : $owner;
    }

    /**
     * `sys_get_temp_dir()` and the shared temporary directories of the system.
     *
     * @return list<string>
     */
    public function temporaryDirectories(): array
    {
        if ($this->temporaryDirectories instanceof Closure) {
            return ($this->temporaryDirectories)();
        }

        return [sys_get_temp_dir(), ...self::SHARED_TEMPORARY];
    }
}
