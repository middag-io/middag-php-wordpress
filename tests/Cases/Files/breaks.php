<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

$store = 'src/Filesystem/WpPrivateFilesystem.php';

return [
    'the digest that the sender says is not looked at' => [
        'by' => ['f06'],
        [$store, 'DigestMismatchException::check($contents, $sha256);', ''],
    ],
    'a taken path is written over' => [
        [$store, '$this->takeFreeName($temporary, $file)', '@rename($temporary, $file)'],
    ],
    'what was written is not compared' => [
        'by' => ['f05'],
        [$store, 'if ($this->compareAfterWrite && ', 'if (false && '],
    ],
    'the risk that the plugin accepted is refused' => [
        'by' => ['f37'],
        [$store, 'if (!$this->acceptNotWhole) {', 'if (true) {'],
    ],
    'the write goes straight into the file' => [
        'by' => ['f36'],
        [$store, "            fclose(\$handle);\n", "            fclose(\$handle);\n            \$temporary = \$file;\n"],
    ],
];
