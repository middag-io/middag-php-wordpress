<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

$database = 'src/Database';

return [
    'what waits for the commit runs at once' => [
        // In d13 the mail is refused inside the transaction, which is another barrier.
        'by' => ['d12'],
        ['src/Database/WpdbConnectionAdapter.php', '$state->works[] = $work;', '$work(true);'],
    ],
    'a version that is recorded is applied again' => [
        'by' => ['m01'],
        ['src/Database/Schema/WpSchemaUpgrader.php', 'if ($stored >= $this->targetVersion) {', 'if (false) {'],
        ['src/Database/Schema/WpSchemaUpgrader.php', 'if ($this->runner->freshInstalledVersion() >= $this->targetVersion) {', 'if (false) {'],
    ],
    'what failed is committed' => [
        ["{$database}/WpdbConnectionAdapter.php", '$this->undo($state, $depth, $savepoint, $throwable);', "\$this->control(\$depth === 0 ? 'COMMIT' : 'ROLLBACK TO SAVEPOINT ' . \$savepoint);"],
    ],
    'a failure that the code caught is forgotten' => [
        ["{$database}/WpdbConnectionAdapter.php", 'if ($first instanceof Throwable && !$state->ended) {', 'if (false) {'],
    ],
    'the version is recorded before the steps' => [
        ["{$database}/Schema/WpSchemaUpgrader.php", '            if ($this->beforeUpgrade instanceof Closure && (', "            \$this->runner->setInstalledVersion(\$this->targetVersion);\n            if (\$this->beforeUpgrade instanceof Closure && ("],
    ],
];
