<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

// The disk of a case, in the place of the functions of PHP that the store of
// the library calls: one that stops in the middle, one that changes a byte, one
// that takes no temporary file and one with no hard links.

namespace Middag\WordPress\Filesystem;

use Middag\Framework\Tests\Cases\Files\Disk;

function file_put_contents(string $file, mixed $data, int $flags = 0): false|int
{
    if (Disk::$stops) {
        \file_put_contents($file, substr((string) $data, 0, 3));

        // The process ends here, as in a machine that turns off: nothing after this line runs.
        posix_kill(posix_getpid(), SIGKILL);
    }

    if (Disk::$changesAByte) {
        \file_put_contents($file, substr((string) $data, 0, -1) . '!');

        return strlen((string) $data);
    }

    return \file_put_contents($file, $data);
}

function is_writable(string $path): bool
{
    return !(Disk::$takesNoTemporary && is_dir($path)) && \is_writable($path);
}

/** The write asks for its temporary file first. */
function fopen(string $file, string $mode): mixed
{
    return Disk::$takesNoTemporary && str_starts_with(basename($file), '.wp-store-') ? false : \fopen($file, $mode);
}
